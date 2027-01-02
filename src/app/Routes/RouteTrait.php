<?php

namespace WPSPCORELITE\App\Routes;

use WPSPCORELITE\App\Auth\Access\AuthorizationException;
use WPSPCORELITE\App\Database\ModelNotFoundException;
use WPSPCORELITE\App\Http\Exceptions\ThrottleRequestsException;
use WPSPCORELITE\App\Http\FormRequest;
use WPSPCORELITE\App\Http\Middleware\ThrottleRequests;
use WPSPCORELITE\App\Http\Request;
use WPSPCORELITE\App\Traits\MiddlewareHeadersTrait;
use WPSPCORELITE\App\Validation\ValidationException;
use WPSPCORELITE\App\View\View;

/**
 * RouteTrait — bản LITE.
 *
 * KHÔNG phụ thuộc Illuminate / Symfony / Laravel Framework. Chỉ dùng PHP 8.0+ và WordPress core.
 *
 * - Response cho $next       → \WP_HTTP_Response.
 * - Container / DI            → container Lite (make / call) nếu có, ngược lại manual DI bằng Reflection.
 * - Ngữ cảnh toàn cục         → chỉ Lite Facade (đã tách theo plugin qua $this->funcs->_getApplication()).
 * - Throttle                  → Lite ThrottleRequests + RateLimiter ('rate.limiter') của plugin.
 *                               Bộ đếm nằm trong cache của plugin => không bao giờ đếm chung với plugin khác.
 * - Không có Eloquent model binding (Lite không có ORM).
 *
 * ---------------------------------------------------------------------
 * CẤU TRÚC FILE (giống nhau giữa WPSPCORE và WPSPCORELITE)
 * ---------------------------------------------------------------------
 *
 * Từ section MIDDLEWARE đến hết section UTILS: GIỐNG HỆT NHAU giữa 2 bản.
 * Section "RIÊNG CỦA BẢN ..." ở cuối file: các method cùng tên, cùng vai trò
 * nhưng khác cách cài đặt do nền tảng (Illuminate hay PHP thuần).
 * Khi compare 2 file, khác biệt chỉ nằm ở: docblock đầu file, các dòng `use`
 * và section cuối.
 *
 * Khi sửa phần chung: sửa ở 1 bản rồi copy nguyên văn sang bản kia.
 *
 * ---------------------------------------------------------------------
 * NGỮ NGHĨA CHUNG (giữ 2 bản giống nhau khi port code)
 * ---------------------------------------------------------------------
 *
 * 1. Middleware trả redirect (3xx) mà KHÔNG gọi $next → FAIL, và response đó
 *    được ghi nhớ để nơi gọi gửi đi (sendBlockedMiddlewareResponse()).
 * 2. Closure middleware nhận thêm $args (tham số thứ 3).
 * 3. Hook args của WordPress (add_action / add_filter) được map theo signature,
 *    có xét type, và ưu tiên cao nhất. Placeholder '' của do_action() không
 *    đối số được bỏ qua (trừ route Filters).
 * 4. Throttle đếm đúng 1 lần cho mỗi (request, signature).
 * 5. [Class, 'method'] ở top-level là middleware lá; truyền 1 middleware đơn lẻ được.
 * 6. Phân quyền kiểu Laravel: middleware 'can:update,post', RouteData::can(),
 *    controller middleware (authorizeResource(), ->middleware()->only(), HasMiddleware)
 *    chạy ngay trước action của route. Xem section AUTHORIZATION.
 *
 * ---------------------------------------------------------------------
 * BẤT BIẾN QUAN TRỌNG (KHÔNG ĐƯỢC PHÁ KHI TỐI ƯU)
 * ---------------------------------------------------------------------
 *
 * 1. Mỗi lần gọi callback, ngữ cảnh container PHẢI trỏ về đúng application
 *    của plugin đang chạy (xem bindContainerContext()). Ngữ cảnh được gắn
 *    TẠI THỜI ĐIỂM GỌI callback, không chỉ lúc tạo closure: giữa 2 thời điểm
 *    đó plugin khác có thể đã chạy.
 *
 * 2. Request dùng để bind PHẢI là request hiện tại của plugin ($this->request,
 *    đã gắn session). Chỉ capture() khi không có. Request mới không có session:
 *    back() không lấy được URL trước, còn errors / old input không đọc được.
 *
 * 3. Dữ liệu theo request (kết quả throttle, response bị chặn) được nhớ theo
 *    TỪNG request object (attributes / WeakMap), không theo spl_object_id.
 */
trait RouteTrait {

	use MiddlewareHeadersTrait;

	/**
	 * Đang chạy request REST nội bộ: bị từ chối thì ném lỗi thay vì gửi response rồi exit (xem Apis::runRestRequest()).
	 */
	protected bool $runningInternalRestRequest = false;

	/*
	 * =====================================================================
	 * MIDDLEWARE
	 * =====================================================================
	 */

	/**
	 * Kiểm tra middleware hiện tại có phải là middleware cuối cùng trong pipeline hay không.
	 *
	 * Hàm chỉ xét các phần tử có key dạng số trong danh sách middleware,
	 * bỏ qua các phần tử cấu hình khác có key dạng chuỗi.
	 *
	 * Middleware được coi là middleware cuối cùng khi phần tử cuối cùng
	 * trong danh sách có dạng:
	 *
	 * [
	 *     TênClassMiddleware::class,
	 *     'handle'
	 * ]
	 *
	 * và tên class trùng với giá trị của tham số $currentClass.
	 *
	 * @param string $currentClass   Tên class middleware cần kiểm tra.
	 * @param mixed  $allMiddlewares Danh sách middleware của pipeline.
	 *
	 * @return bool
	 */
	protected function isLastMiddleware($currentClass, $allMiddlewares) {
		if (!is_array($allMiddlewares)) {
			return false;
		}

		// Lọc chỉ lấy key dạng số (0,1,2...)
		$middlewares = array_filter($allMiddlewares, 'is_int', ARRAY_FILTER_USE_KEY);

		if (empty($middlewares)) {
			return false;
		}

		// Lấy phần tử cuối cùng
		$last = end($middlewares);

		// dạng: [ 'ClassName', 'handle' ]
		return is_array($last) && isset($last[0]) && $last[0] === $currentClass;
	}

	/**
	 * Kiểm tra xem route hiện tại có vượt qua toàn bộ middleware hay không.
	 *
	 * Middleware được tổ chức thành nhiều "block middleware".
	 * Mỗi block có thể chứa một hoặc nhiều middleware và có thể định nghĩa
	 * quan hệ đánh giá thông qua key `relation`:
	 *
	 * - AND: tất cả middleware trong block phải PASS.
	 * - OR : chỉ cần một middleware trong block PASS.
	 *
	 * Route chỉ được coi là PASS khi tất cả các block middleware đều PASS.
	 * Block có thể lồng nhau vô hạn cấp (phần tử con là mảng có key 'relation').
	 * Đánh giá có short-circuit: AND dừng ở FAIL đầu tiên, OR dừng ở PASS đầu tiên,
	 * nên các middleware phía sau sẽ KHÔNG chạy.
	 *
	 * Phần tử top-level có thể là:
	 * - Mảng block (có hoặc không có 'relation', mặc định AND).
	 * - Middleware lá: string / Closure / [ClassName::class, 'method'].
	 *
	 * Middleware hỗ trợ các định dạng:
	 *
	 * - Closure                       → function($request, $next, $args)
	 * - ClassName::class
	 * - [ClassName::class, 'method']
	 * - 'throttle:60,1' / 'throttle:30rpm' / ['throttle:api'] / ThrottleRequests::using('api')
	 * - 'can:update,post' / 'can:create,App\Models\Post' / Authorize::using('update', 'post')
	 *   (Gate / Policy, xem runCanMiddleware())
	 * - 'auth:sanctum' / RoleMiddleware::class . ':editor' / [ClassName::class, 'tên:giá trị']
	 *   (tên ngắn và tham số, xem classMiddlewareLeaf())
	 *
	 * Giá trị trả về của middleware:
	 *
	 * - true / false                        : PASS / FAIL
	 * - \WP_Error                           : FAIL
	 * - Response status >= 400              : FAIL
	 * - Response 3xx mà KHÔNG gọi $next     : FAIL (middleware đang chặn + redirect, vd: redirect login)
	 * - Response còn lại / null             : PASS
	 *
	 * Header và cookie đặt trên response của $next($request) được chuyển sang kết quả thật của route (xem MiddlewareHeadersTrait).
	 * Action chạy sau khi mọi middleware đã chạy xong, nên nội dung và mã trạng thái đặt trên response đó không có tác dụng.
	 *
	 * Khi FAIL vì một Response, response đó được ghi nhớ:
	 * nơi gọi dùng sendBlockedMiddlewareResponse() để gửi redirect / lỗi đi.
	 *
	 * Thông tin block hiện tại sẽ được truyền vào `$args['current_block_middleware']`
	 * (middleware dạng class nhận qua DI param tên `$args`, Closure nhận ở tham số thứ 3).
	 *
	 * Ví dụ:
	 *
	 * [
	 *     [
	 *         'relation' => 'AND',
	 *         AuthMiddleware::class,
	 *         VerifiedMiddleware::class,
	 *     ],
	 *     [
	 *         'relation' => 'OR',
	 *         AdminMiddleware::class,
	 *         ManagerMiddleware::class,
	 *     ],
	 * ]
	 *
	 * Trong ví dụ trên:
	 * - AuthMiddleware và VerifiedMiddleware đều phải PASS.
	 * - AdminMiddleware hoặc ManagerMiddleware chỉ cần một PASS.
	 *
	 * Luồng xử lý:
	 *
	 * isPassedMiddleware()
	 *  └─ evaluateMiddlewareBlock()      block AND / OR
	 *      └─ evaluateMiddlewareNode()   block con hoặc middleware lá
	 *          ├─ normalizeMiddlewareLeaf()
	 *          └─ runMiddlewareLeaf()
	 *              ├─ runThrottleMiddleware()
	 *              ├─ runCanMiddleware()
	 *              └─ isPassedResult()
	 *
	 * @param array $middlewares Danh sách middleware block cần kiểm tra.
	 * @param mixed $request     Request hiện tại. Nếu null sẽ tự động lấy từ container.
	 * @param array $args        Dữ liệu bổ sung được truyền vào middleware.
	 *
	 * @return bool Trả về true nếu toàn bộ middleware đều PASS, ngược lại false.
	 */
	protected function isPassedMiddleware($middlewares = [], $request = null, $args = []) {
		$request = $request ?? $this->resolveCurrentRequest();

		// Middleware gọi helper / facade (auth(), redirect(), session(), RateLimiter::...)
		// → phải chạy trong đúng container của plugin này, không phải plugin chạy trước.
		$this->bindContainerContext();

		// Mỗi lần đánh giá bắt đầu sạch: bỏ response bị chặn và message phân quyền
		// của lần đánh giá trước (không để lý do cũ lọt sang route / lần kiểm tra khác).
		$this->forgetBlockedMiddlewareResponse($request);
		$this->requestStash($request, $this->authorizationMessageKey(), null);
		$this->requestStash($request, $this->middlewareHeadersKey('passed'), null);

		// Không có middleware → pass
		if (empty($middlewares)) {
			return true;
		}

		// Cho phép truyền 1 middleware đơn lẻ (string / Closure) thay vì mảng.
		// Không dùng (array) vì (array)$closure = [] → middleware bị bỏ qua.
		if (!is_array($middlewares)) {
			$middlewares = [$middlewares];
		}

		$args        = (array)$args;
		$middlewares = $this->withoutExcludedMiddleware($middlewares, $args['route'] ?? null);

		// Mỗi phần tử top-level là 1 block. Route PASS khi TẤT CẢ block PASS.
		foreach ($middlewares as $blockMiddleware) {
			$passed = (is_array($blockMiddleware) && !$this->isClassMethodLeaf($blockMiddleware))
				? $this->evaluateMiddlewareBlock($blockMiddleware, $args, $request)
				: $this->evaluateMiddlewareNode($blockMiddleware, $args, $request); // top-level lá: string / Closure / [Class, 'method']

			if (!$passed) {
				return false;
			}
		}

		$this->forgetBlockedMiddlewareResponse($request);

		// Chưa gửi: route này có thể không phải trang đang mở, vd: các menu quản trị khác.
		if (($args['route'] ?? null) instanceof RouteData) {
			$this->requestStash($request, $this->middlewareHeadersKey($args['route']), $this->requestStash($request, $this->middlewareHeadersKey('passed')));
		}

		return true;
	}

	/**
	 * Bỏ các middleware mà action của route loại ra bằng #[WithoutMiddleware(...)] (Laravel), kể cả middleware khai báo ở route
	 * và ở nhóm route.
	 *
	 * Phải bỏ hẳn khỏi cây chứ không coi là "đạt": trong nhóm OR, một phần tử đạt sẽ mở route cho mọi người.
	 */
	protected function withoutExcludedMiddleware(array $middlewares, $route): array {
		$callback = $route instanceof RouteData ? $route->callback : null;

		if (!is_array($callback) || !isset($callback[0], $callback[1]) || !is_string($callback[1])) {
			return $middlewares;
		}

		$excluded = $this->controllerAttributes($callback[0], $callback[1], 'Illuminate\\Routing\\Attributes\\Controllers\\WithoutMiddleware');

		if (empty($excluded)) {
			return $middlewares;
		}

		$excluded = array_map([$this, 'middlewareFullName'], $excluded);

		// Phân biệt nhóm và middleware lá giống isPassedMiddleware() (cấp ngoài cùng) và evaluateMiddlewareBlock() (các cấp trong).
		$filter = function(array $nodes, bool $isRoot = false) use (&$filter, $excluded) {
			foreach ($nodes as $key => $node) {
				if ($key === 'relation') {
					continue;
				}

				if (is_array($node) && ($isRoot ? !$this->isClassMethodLeaf($node) : array_key_exists('relation', $node))) {
					$nodes[$key] = $filter($node);
				}
				elseif ($this->isExcludedMiddleware($node, $excluded)) {
					unset($nodes[$key]);
				}
			}

			return $nodes;
		};

		return $filter($middlewares, true);
	}

	/**
	 * Giống Laravel: trùng tên (kèm tham số), hoặc là class con của class bị loại. Closure không loại được.
	 */
	protected function isExcludedMiddleware($middleware, array $excluded): bool {
		$name = is_array($middleware) ? ($middleware[0] ?? null) : $middleware;

		if (!is_string($name)) {
			return false;
		}

		$name = $this->middlewareFullName($name);

		foreach ($excluded as $exclude) {
			if ($name === $exclude || (class_exists($name) && class_exists($exclude) && is_subclass_of($name, $exclude))) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Đổi tên ngắn thành tên class để so sánh: 'auth:api' → 'Illuminate\Auth\Middleware\Authenticate:api'.
	 */
	protected function middlewareFullName(string $name): string {
		[$class, $params] = array_pad(explode(':', ltrim($name, '\\'), 2), 2, null);

		if (!class_exists($class)) {
			$target = $this->middlewareAlias($class);
			$class  = is_string($target) ? ltrim($target, '\\') : $class;
		}

		return $params === null ? $class : $class . ':' . $params;
	}

	/**
	 * Mảng có phải middleware lá dạng [ClassName::class, 'method'] hay không.
	 *
	 * Chỉ trả true khi KHÔNG thể là block: đúng 2 phần tử key 0/1, phần tử sau KHÔNG
	 * phải class, và:
	 * - phần tử đầu là class tồn tại, phần tử sau là method của class đó; hoặc
	 * - phần tử sau là 'handle' (dạng [middleware, 'handle'] do BaseRoute / RouteData chuẩn hoá ra).
	 *
	 * ['can:a', 'can:b'] là block gồm hai middleware, không phải middleware lá.
	 * Một block [A, 'x'] với 'x' không phải class thì vốn đã luôn FAIL,
	 * nên nhận diện này không làm thay đổi route nào đang chạy đúng.
	 */
	protected function isClassMethodLeaf(array $node): bool {
		if (
			count($node) !== 2
			|| !isset($node[0], $node[1])
			|| !is_string($node[0])
			|| !is_string($node[1])
			|| class_exists($node[1])
		) {
			return false;
		}

		// ['can:update,post', 'handle'], ['auth:sanctum', 'handle'], [RoleMiddleware::class . ':editor', 'handle']...
		if ($node[1] === 'handle') {
			return true;
		}

		return class_exists($node[0]) && method_exists($node[0], $node[1]);
	}

	/**
	 * Đánh giá 1 node: middleware lá hoặc block con (mảng có key 'relation').
	 *
	 * Mảng KHÔNG có 'relation' ở cấp này được hiểu là middleware lá dạng
	 * [Class, 'method'] / ['throttle:...'].
	 */
	protected function evaluateMiddlewareNode($node, array $args, $request): bool {
		if (is_array($node) && array_key_exists('relation', $node)) {
			return $this->evaluateMiddlewareBlock($node, $args, $request);
		}

		$mw = $this->normalizeMiddlewareLeaf($node, $args);

		// Để trống → không có gì phải kiểm tra.
		if ($mw === null) {
			return true;
		}

		return $this->runMiddlewareLeaf($mw, $request);
	}

	/**
	 * Đánh giá 1 block theo relation (mặc định AND).
	 * Các phần tử con có thể là middleware lá hoặc block con lồng nhau, đệ quy vô hạn cấp.
	 */
	protected function evaluateMiddlewareBlock(array $block, array $args, $request): bool {
		$relation = strtoupper((string)($block['relation'] ?? 'AND'));

		// Bỏ phần tử để trống: trong nhóm OR, một phần tử null được tính là đạt thì route mở cho mọi người.
		$block = array_filter($block, fn($child) => !$this->isEmptyMiddleware($child));

		// Block gốc (còn 'relation') cho middleware đọc.
		$args['current_block_middleware'] = $block;

		$children = $block;
		unset($children['relation']);

		if (empty($children)) {
			return true;
		}

		if ($relation === 'OR') {
			// Nhánh OR thua rồi nhánh sau thắng: response "chặn" và message phân quyền của
			// nhánh thua không phải lý do route bị chặn → khôi phục trạng thái trước block.
			$before        = $this->getBlockedMiddlewareResponse($request);
			$beforeMessage = $this->requestStash($request, $this->authorizationMessageKey());
			$headersKey    = $this->middlewareHeadersKey('passed');
			$beforeHeaders = $this->requestStash($request, $headersKey);

			foreach ($children as $child) {
				if ($this->evaluateMiddlewareNode($child, $args, $request)) {
					$this->requestStash($request, $this->blockedMiddlewareResponseKey(), $before);
					$this->requestStash($request, $this->authorizationMessageKey(), $beforeMessage);
					return true;
				}

				// Nhánh thua có thể gồm vài middleware đã cho qua → bỏ header của chúng.
				$this->requestStash($request, $headersKey, $beforeHeaders);
			}
			return false;
		}

		// AND
		foreach ($children as $child) {
			if (!$this->evaluateMiddlewareNode($child, $args, $request)) return false;
		}
		return true;
	}

	/**
	 * Middleware để trống, vd: ->middleware($condition ? A::class : null): null, false, [] hoặc nhóm chỉ gồm các phần tử như vậy.
	 */
	protected function isEmptyMiddleware($node): bool {
		if (!is_array($node) || !array_key_exists('relation', $node)) {
			return $node === null || $node === false || $node === [];
		}

		unset($node['relation']);

		foreach ($node as $child) {
			if (!$this->isEmptyMiddleware($child)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Chuẩn hoá 1 middleware "lá" (Closure / string / [class, method]) thành dạng runtime, null = để trống.
	 */
	protected function normalizeMiddlewareLeaf($mw, array $args): ?array {
		if ($mw instanceof \Closure) {
			return ['type' => 'closure', 'closure' => $mw, 'args' => $args];
		}

		if (is_array($mw) && isset($mw[0]) && is_string($mw[0])) {
			$method   = $mw[1] ?? 'handle';
			$can      = $this->canSignature($mw[0]);
			$throttle = $this->throttleSignature($mw[0]);

			// [['can:a', 'can:b']] thiếu 'relation' → báo lỗi, không lặng lẽ bỏ middleware thứ hai.
			if (($can || $throttle) && $method !== 'handle') {
				return ['type' => 'invalid', 'message' => sprintf('Middleware [%s] has no method [%s].', $mw[0], is_string($method) ? $method : get_debug_type($method))];
			}

			if ($can) {
				return ['type' => 'can', 'value' => $can, 'args' => $args];
			}
			if ($throttle) {
				return ['type' => 'throttle', 'value' => $throttle, 'args' => $args];
			}
			return $this->classMiddlewareLeaf($mw[0], $method, $args);
		}

		if (is_string($mw)) {
			if ($can = $this->canSignature($mw)) {
				return ['type' => 'can', 'value' => $can, 'args' => $args];
			}
			if ($throttle = $this->throttleSignature($mw)) {
				return ['type' => 'throttle', 'value' => $throttle, 'args' => $args];
			}
			return $this->classMiddlewareLeaf($mw, 'handle', $args);
		}

		if ($this->isEmptyMiddleware($mw)) {
			return null;
		}

		// new A(), [new A(), 'handle'], [[A::class, 'handle'], [B::class, 'handle']] thiếu 'relation'...
		return ['type' => 'invalid', 'message' => sprintf(
			'Route middleware of type [%s] is not supported. Use a class name, a Closure or a block with "relation".',
			get_debug_type(is_array($mw) ? reset($mw) : $mw)
		)];
	}

	/**
	 * 'throttle', 'throttle:60,1', 'throttle:30rpm' → giữ nguyên.\
	 * ThrottleRequests::using('30rpm') / ThrottleRequests::with(60, 1) (dạng "Class:tham số") → 'throttle:30rpm'.\
	 * Không phải throttle → null.
	 */
	protected function throttleSignature(string $mw): ?string {
		if ($mw === 'throttle' || str_starts_with($mw, 'throttle:')) {
			return $mw;
		}

		$parts = explode(':', $mw, 2);

		if (is_a(ltrim($parts[0], '\\'), ThrottleRequests::class, true)) {
			return isset($parts[1]) && $parts[1] !== '' ? 'throttle:' . $parts[1] : 'throttle';
		}

		return null;
	}

	/**
	 * 'can:update,post' → giữ nguyên.\
	 * Authorize::using('update', 'post') (dạng "Illuminate\Auth\Middleware\Authorize:update,post") → 'can:update,post'.\
	 * Không phải can → null.
	 */
	protected function canSignature(string $mw): ?string {
		if (str_starts_with($mw, 'can:')) {
			return $mw;
		}

		$parts = explode(':', $mw, 2);

		if (isset($parts[1]) && $parts[1] !== '' && ltrim($parts[0], '\\') === 'Illuminate\\Auth\\Middleware\\Authorize') {
			return 'can:' . $parts[1];
		}

		return null;
	}

	/**
	 * Chạy 1 middleware đã normalize, trả về true (PASS) / false (FAIL).
	 * FAIL vì một Response → ghi nhớ response đó (xem sendBlockedMiddlewareResponse()).
	 */
	protected function runMiddlewareLeaf(array $mw, $request): bool {
		if ($mw['type'] === 'throttle') {
			return $this->runThrottleMiddleware($mw['value'], $request);
		}

		if ($mw['type'] === 'can') {
			return $this->runCanMiddleware($mw['value'], $request, $mw['args']);
		}

		if ($mw['type'] === 'invalid') {
			return $this->blockInvalidMiddleware($mw['message'], $request);
		}

		// Theo dõi middleware có gọi $next hay không → phân biệt "cho qua" và "chặn + redirect".
		$nextResponse = null;
		$next         = function() use (&$nextResponse) {
			return $nextResponse ??= $this->makeNextResponse();
		};

		try {
			if ($mw['type'] === 'closure') {
				// Tham số thừa được PHP bỏ qua nếu closure không khai báo $args.
				$res = ($mw['closure'])($request, $next, $mw['args']);
			}
			else {
				$instance = $this->containerMake($mw['class']);

				$this->rememberTerminableMiddleware($instance, $request);

				$res = $this->callMiddleware([$instance, $mw['method']], $request, $next, $mw['args'], $mw['params']);
			}
		}
		catch (\Throwable $e) {
			// abort(), $this->authorize()... trong middleware = chặn route này. Lỗi thật được ném lại.
			$this->blockByException($e, $request);
			return false;
		}

		$passed = $this->isPassedResult($res, $nextResponse !== null);

		if (!$passed) {
			$this->rememberBlockedMiddlewareResponse($request, $res);
		}
		elseif ($nextResponse !== null && is_object($res)) {
			$this->rememberMiddlewareHeaders($request, $res, $nextResponse);
		}

		return $passed;
	}

	/**
	 * Quy đổi kết quả trả về của middleware thành PASS (true) / FAIL (false).
	 */
	protected function isPassedResult($res, bool $nextCalled = true): bool {
		if (is_bool($res)) {
			return $res;
		}

		if ($res instanceof \WP_Error) {
			return false;
		}

		$status = $this->getResponseStatusCode($res);

		if ($status === null) {
			return true;
		}

		if ($status >= 400) {
			return false;
		}

		// Redirect mà không đi qua $next = middleware đang chặn request.
		if ($status >= 300 && !$nextCalled) {
			return false;
		}

		return true;
	}

	/**
	 * Chạy throttle: ThrottleRequests + RateLimiter của plugin.\
	 * Mỗi signature (vd: 'throttle:60,1', 'throttle:30rpm') chỉ đếm đúng 1 lần / request:
	 * cùng 1 signature xuất hiện ở nhiều block / nhiều route trong 1 request chỉ tăng bộ đếm 1 lần.
	 *
	 * - 'throttle'               → 60 request / phút
	 * - 'throttle:60,1'          → 60 request / 1 phút
	 * - 'throttle:100,60,export' → 100 request / giờ, bộ đếm riêng "export"
	 * - 'throttle:10|60,1'       → khách 10, user đăng nhập 60 / phút
	 * - 'throttle:30rpm'         → named limiter: RateLimiter::for('30rpm', fn($request) => Limit::perMinute(30))
	 *
	 * Vượt giới hạn / lỗi → dừng request luôn (xem respondThrottleFailure()):
	 * 429 (JSON nếu client muốn JSON, ngược lại wp_die) + Retry-After / X-RateLimit-*.
	 */
	protected function runThrottleMiddleware(string $value, $request): bool {
		$memoKey = '_' . $this->hookPrefix() . '_throttle.' . $value;
		$cached  = $this->requestStash($request, $memoKey);

		if ($cached !== null) {
			return (bool)$cached; // dùng lại kết quả, không increment/ghi cache lần nữa
		}

		$parts      = explode(':', $value, 2);
		$parameters = (isset($parts[1]) && $parts[1] !== '') ? array_map('trim', explode(',', $parts[1])) : [];
		$passed     = false;

		try {
			$middleware = $this->makeThrottleMiddleware($parameters);

			$response = $middleware->handle($request, function() {
				return $this->makeNextResponse();
			}, ...$parameters);

			// X-RateLimit-* được gắn vào response giả của $next → gửi ra client.
			$this->sendHeaders($this->rateLimitHeaders($response));

			$passed = true;
		}
		catch (\Throwable $e) {
			$this->respondThrottleFailure($e);
		}

		$this->requestStash($request, $memoKey, $passed);

		return $passed;
	}

	/**
	 * Lấy các header Retry-After / X-RateLimit-* từ response (duck-typing).
	 * Chỉ lấy các header này để không gửi nhầm Cache-Control / Date của response giả.
	 */
	protected function rateLimitHeaders($response): array {
		if (!is_object($response)) {
			return [];
		}

		if (method_exists($response, 'get_headers')) {
			$headers = (array)$response->get_headers();
		}
		elseif (isset($response->headers) && is_object($response->headers) && method_exists($response->headers, 'all')) {
			$headers = (array)$response->headers->all();
		}
		else {
			return [];
		}

		return array_filter($headers, function($name) {
			$name = strtolower((string)$name);
			return str_starts_with($name, 'x-ratelimit-') || $name === 'retry-after';
		}, ARRAY_FILTER_USE_KEY);
	}

	/*
	 * =====================================================================
	 * AUTHORIZATION (GATE / POLICY)
	 * =====================================================================
	 *
	 * 3 cách dùng, cùng 1 cơ chế:
	 *
	 * 1. Middleware ở route:  Route::middleware('can:update,post')->get(...)
	 *                         Route::get(...)->middleware(Authorize::using('update', 'post'))
	 * 2. RouteData::can():    Route::get(...)->can('update', 'post')   (giống Laravel 12)
	 * 3. Controller middleware trong page class (chạy ngay trước action của route):
	 *    $this->authorizeResource(Post::class, 'post');                 (AuthorizesRequests)
	 *    $this->middleware('can:update,post')->only('edit', 'update');
	 *    hoặc implements HasMiddleware + static middleware() (Laravel 11+).
	 *
	 * Tham số model ('post') được resolve giống Authorize middleware của Laravel:
	 * - Có dấu "\"      → tên class, giữ nguyên (viewAny / create): 'can:create,App\Models\Post'.
	 * - Trong nháy      → chuỗi literal: "can:edit,'draft'".
	 * - Còn lại         → tham số route cùng tên (xem resolveMiddlewareParameter()):
	 *                     action khai báo kiểu Model → model binding; ngược lại giá trị thô.
	 */

	/**
	 * Chạy middleware 'can:ability,model1,model2...'.
	 *
	 * Từ chối → FAIL. Message của Policy (Response::deny('...')) được nhớ lại để nơi gọi
	 * hiển thị (xem lastAuthorizationMessage()), kèm action "{app}_authorization_denied".
	 */
	protected function runCanMiddleware(string $value, $request, array $args): bool {
		$parts   = array_map('trim', explode(',', substr($value, 4)));
		$ability = array_shift($parts);

		if ($ability === '') {
			return false;
		}

		$arguments = [];
		try {
			foreach ($parts as $model) {
				if ($model !== '') {
					$arguments[] = $this->resolveAuthorizationArgument($model, $request, $args);
				}
			}
		}
		catch (\Throwable $e) {
			if ($this->getResponseStatusCode($e) === null) {
				throw $e;
			}

			// Tham số không hợp lệ (404) = chặn route này, trang lỗi chỉ gửi khi route được truy cập.
			$this->rememberBlockedMiddlewareResponse($request, $e);
			return false;
		}

		[$allowed, $message, $status] = $this->authorizeAbility($ability, $arguments, $request);

		if (!$allowed) {
			// Policy từ chối bằng denyAsNotFound() / denyWithStatus() → trang lỗi mang đúng mã đó thay vì 403.
			if ($status !== null) {
				$this->rememberBlockedMiddlewareResponse($request, $this->makeDenialException($status, (string)$message));
			}

			// Lý do do chính Policy đưa ra, khác với dòng chẩn đoán và message mặc định bên dưới (xem rememberPolicyDenial()).
			$reason = $message ?: ($this->requestStash($request, $this->authorizationMessageKey())['reason'] ?? null);

			// WP_DEBUG + Gate từ chối mà không có message (thường là Gate không gọi tới Policy):
			// tự chẩn đoán để biết vì sao (user, đối số, Policy...).
			if (!$message && defined('WP_DEBUG') && WP_DEBUG) {
				$message = $value . ' is denied. ' . $this->describeAuthorizationContext($ability, $arguments);
			}

			$this->requestStash($request, $this->authorizationMessageKey(), [
				'message' => $message ?: 'This action is unauthorized.',
				'reason'  => $reason,
			]);

			if (function_exists('do_action')) {
				do_action($this->hookPrefix() . '_authorization_denied', $ability, $arguments, $message, $request);
			}
		}

		return $allowed;
	}

	/**
	 * 1 tham số của 'can:' → đối số cho Gate (giống Authorize::getModel() của Laravel).
	 */
	protected function resolveAuthorizationArgument(string $model, $request, array $args) {
		$model = trim($model);

		// Tên class (vd: App\Models\Post) → giữ nguyên, Gate tìm Policy theo class.
		if (str_contains($model, '\\')) {
			return $model;
		}

		$value = $this->resolveMiddlewareParameter($model, $request, $args);

		if ($value !== null) {
			return $value;
		}

		// Class không có namespace (vd: \WP_Post::class → 'WP_Post'): không có tham số route cùng tên
		// → coi là tên class, để ->can('view', \WP_Post::class) tìm được Policy như tên class có namespace.
		if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $model) && (class_exists($model) || interface_exists($model))) {
			return $model;
		}

		// Chuỗi literal trong nháy: 'draft' / "draft".
		return preg_match('/^[\'"](.*)[\'"]$/', $model, $matches) ? $matches[1] : null;
	}

	/**
	 * Giá trị tham số route $name tại thời điểm chạy middleware.
	 *
	 * Thứ tự:
	 * 1) $args['parameters'] — params đã bind (controller middleware chạy ngay trước action).
	 * 2) Action của route (RouteData::$callback) khai báo param $name kiểu Model hoặc enum
	 *    → model binding (xem resolveModelParam()), case của enum (xem resolveEnumParam()).
	 * 3) Giá trị thô, đọc theo cùng thứ tự với action (xem routeInput()).
	 *
	 * Route chưa chạy getCallParams() khi middleware được đánh giá, nên phải tự
	 * so khớp fullPath với URL hiện tại (xem routeMatchSources()).
	 *
	 * Không tìm thấy model / case của enum: gửi trang lỗi 404 nếu route đang được truy cập, ngược lại chỉ chặn riêng route này
	 * (xem isServingRoute()).
	 */
	protected function resolveMiddlewareParameter(string $name, $request, array $args) {
		if (isset($args['parameters']) && is_array($args['parameters']) && array_key_exists($name, $args['parameters'])) {
			return $args['parameters'][$name];
		}

		$route = $args['route'] ?? null;

		if (!$route instanceof RouteData) {
			return null;
		}

		$sources = $this->routeMatchSources($route, $request, $args['wpRestRequest'] ?? null);
		$param   = $this->routeActionParameter($route, $name);

		// #[CurrentUser] $user...: action không nhận giá trị này từ request, nên chỉ được đọc {user} trong đường dẫn.
		if ($param !== null && $this->contextualAttribute($param)) {
			$sources = ['named' => $sources['named']];
		}

		if ($param !== null) {
			[$isBound, $value] = $this->resolveBoundParam($param, $sources, $this->isServingRoute($route, $request));
			if ($isBound) {
				return $value;
			}
		}

		unset($sources['args']);

		return $this->routeInput($sources, $name)[1];
	}

	/**
	 * Route này có đang được truy cập không?
	 *
	 * Trang quản trị, shortcode, widget, post type... chạy middleware trên mọi trang để biết có được đăng ký hay không. Nếu một route
	 * trong số đó dừng cả request thì Dashboard và các trang không liên quan cũng báo 404.
	 */
	protected function isServingRoute(RouteData $route, $request): bool {
		// Các loại này chỉ chạy middleware sau khi URL đã khớp.
		if (in_array($route->type, ['Apis', 'Ajaxs', 'FrontPages', 'RewriteFrontPages'], true)) {
			return true;
		}

		// Cùng điều kiện với AdminPages::executeMethodGet().
		return $route->type === 'AdminPages'
			&& ($request->get('page') == $route->fullPath || $this->funcs->_matchRoutePath($route->fullPath, $request->getRequestUri()));
	}

	/**
	 * Giá trị của tham số $name: lấy từ nguồn đầu tiên trong $sources có tham số đó.
	 *
	 * Middleware ("can:edit_post,id"), model binding và action đều phải đọc qua hàm này. Nếu mỗi nơi theo một thứ tự riêng thì
	 * "?id=<bài của tôi>" gửi kèm POST "id=<bài của người khác>" qua được bước kiểm quyền, còn action lại nhận bài của người khác.
	 *
	 * @return array{0: bool, 1: mixed} [có tham số này?, giá trị].
	 */
	protected function routeInput(array $sources, string $name): array {
		foreach ($sources as $values) {
			if (array_key_exists($name, $values)) {
				return [true, $values[$name]];
			}
		}

		return [false, null];
	}

	/**
	 * Dữ liệu của request theo thứ tự ưu tiên: capture trong đường dẫn → request attributes → POST → query.
	 *
	 * PHP đã giải mã GET / POST, capture được giải mã ở matchedRouteUri() / restRouteMatches(): không giải mã thêm lần nào nữa,
	 * nếu không "C++" thành "C  " và "100%25" thành "100%".
	 */
	protected function requestSources(array $matches, $request, $wpRestRequest = null): array {
		[$query, $post] = $this->requestInput($request, $wpRestRequest);

		return [
			'named'      => array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY),
			'attributes' => $this->requestBag($request, 'attributes'),
			'post'       => $post,
			'query'      => $query,
		];
	}

	/**
	 * Nguồn dữ liệu của route cho request hiện tại (giống nhánh "route khớp" của getCallParams()), kèm RouteData::$args ở cuối.
	 */
	protected function routeMatchSources(RouteData $route, $request, $wpRestRequest = null): array {
		$requestPath = (is_object($request) && method_exists($request, 'getRequestUri'))
			? (string)$request->getRequestUri()
			: (string)($_SERVER['REQUEST_URI'] ?? '');

		$fullPath  = (string)$route->fullPath;
		$regexPath = $this->funcs->_regexPath($fullPath, $route->args['force_regex'] ?? false);
		$matches   = [];

		if ($wpRestRequest instanceof \WP_REST_Request) {
			$matches = $this->restRouteMatches($wpRestRequest, $route, $regexPath);
		}
		elseif (!empty($regexPath)) {
			$this->matchedRouteUri($route, $fullPath, $regexPath, $requestPath, $matches);
		}

		return $this->requestSources((array)$matches, $request, $wpRestRequest) + ['args' => (array)$route->args];
	}

	/**
	 * Các capture của route REST, lấy từ request của WordPress (WordPress đã khớp route này).
	 *
	 * Không lấy từ URL: URL có thể kèm "?a=1" ngay sau tham số cuối, còn rest_do_request() gọi route không qua URL.
	 */
	protected function restRouteMatches(\WP_REST_Request $wpRestRequest, $route, $regexPath): array {
		// Ghép giống lúc đăng ký với register_rest_route(), xem Apis::registerRestRoute().
		$namespace = trim(($route->namespace ?? $this->defaultNamespace) . '/' . ($route->version ?? $this->defaultVersion), '/');

		$this->funcs->_pregMatch('#^/' . $namespace . '/(?:' . trim($regexPath, '\/') . ')$#iu', $wpRestRequest->get_route(), $matches);

		$captures = array_replace((array)$matches, $wpRestRequest->get_url_params());

		// "?rest_route=/ns/v1/a%20b": PHP đã giải mã khi đọc $_GET. "/wp-json/ns/v1/a%20b": WordPress giữ nguyên "%20".
		return isset($_REQUEST['rest_route']) && !$this->isInternalRestRequest($wpRestRequest) ? $captures : $this->decodeCaptures($captures);
	}

	/**
	 * Capture lấy từ URL còn ở dạng mã hóa ("a%20b") → giải mã một lần, giống $_GET.
	 */
	protected function decodeCaptures(array $matches): array {
		return array_map(fn($value) => is_string($value) ? urldecode($value) : $value, $matches);
	}

	/**
	 * Các capture dùng theo thứ tự cho những tham số không có capture cùng tên.
	 *
	 * preg_match() trả capture có tên hai lần (['id' => '3', 1 => '3']). Tham số $id đã nhận theo tên thì không dùng lại
	 * cho tham số khác: với "post/{id}", fn($id, $page = 1) phải nhận $page = 1.
	 * Capture không có tham số cùng tên vẫn dùng theo thứ tự, như Laravel: "post/{id}" với fn($postId).
	 */
	protected function positionalCaptures(array $matches, array $parameters): array {
		$names  = array_map(fn($param) => $param->getName(), $parameters);
		$values = [];
		$bound  = false;

		foreach ($matches as $key => $value) {
			if (is_string($key)) {
				$bound = in_array($key, $names, true);
				continue;
			}

			if ($key > 0 && !$bound) {
				$values[] = $value;
			}

			$bound = false;
		}

		return $values;
	}

	/**
	 * Request REST được gọi từ trong PHP (rest_do_request(), "_embed"), không phải request mà trình duyệt đang gửi.
	 */
	protected function isInternalRestRequest(\WP_REST_Request $wpRestRequest): bool {
		static $served = null;

		if (untrailingslashit($GLOBALS['wp']->query_vars['rest_route'] ?? '') !== $wpRestRequest->get_route()) {
			return true;
		}

		// POST sach gọi nội bộ GET sach: cùng đường dẫn nhưng là request khác.
		$served ??= $wpRestRequest;

		return $served !== $wpRestRequest;
	}

	/**
	 * [GET, POST] dùng cho tham số của route.
	 *
	 * Request REST nội bộ → lấy dữ liệu của chính request đó, không lấy $_GET / $_POST của trang đang mở.
	 */
	protected function requestInput($request, $wpRestRequest = null): array {
		if ($wpRestRequest instanceof \WP_REST_Request && $this->isInternalRestRequest($wpRestRequest)) {
			return [$wpRestRequest->get_query_params(), $wpRestRequest->get_json_params() ?: $wpRestRequest->get_body_params()];
		}

		return [$this->requestBag($request, 'query'), $this->requestBag($request, 'request')];
	}

	/**
	 * URL khớp với route, kèm các capture (đã giải mã) trong $matches; null nếu không khớp.
	 *
	 * - Trang admin: thử cả bản viết lại theo thứ tự tham số của route (xem Funcs::_adminRouteUris()),
	 *   để action nhận đủ tham số khi URL viết khác thứ tự.
	 * - Trang front: thử đường dẫn không kèm query string trước, để "/blog/abc?utm=1" cho ra {slug} = "abc", không phải "abc?utm=1".
	 */
	protected function matchedRouteUri($route, $fullPath, $regexPath, $requestPath, &$matches = []): ?string {
		$uris = match ($route instanceof RouteData ? $route->type : null) {
			'AdminPages'                      => $this->funcs->_adminRouteUris($fullPath, $requestPath),
			'FrontPages', 'RewriteFrontPages' => $this->requestPathCandidates((string)$fullPath, (string)$requestPath),
			default                           => [(string)$requestPath],
		};

		foreach ($uris as $uri) {
			if ($this->funcs->_pregMatch('#' . $regexPath . '#iu', $uri, $matches) || $this->funcs->_pregMatch('#' . $fullPath . '#iu', $uri, $matches)) {
				$matches = $this->decodeCaptures($matches);
				return $uri;
			}
		}

		$matches = [];

		return null;
	}

	/**
	 * Các dạng của URL hiện tại dùng để so khớp route, theo thứ tự ưu tiên.
	 *
	 * Query string và dấu "/" cuối không thuộc đường dẫn, nên /login?a=1 và /login/ vẫn khớp route "login".
	 * Route tự bắt query string (có "\?" hoặc nhóm tên "queries") thì so với URL đầy đủ trước.
	 */
	protected function requestPathCandidates(string $fullPath, string $requestUri): array {
		[$path, $query] = array_pad(explode('?', $requestUri, 2), 2, null);

		$candidates = [$path, rtrim($path, '/')];
		$full       = [$requestUri, rtrim($path, '/') . ($query === null ? '' : '?' . $query)];

		$capturesQuery = str_contains($fullPath, '\\?') || str_contains($fullPath, '(?P<queries>');

		return array_values(array_unique($capturesQuery ? array_merge($full, $candidates) : array_merge($candidates, $full)));
	}

	/**
	 * ReflectionParameter tên $name của action route ([Class, 'method']), hoặc null.
	 */
	protected function routeActionParameter(RouteData $route, string $name): ?\ReflectionParameter {
		$callback = $route->callback;

		try {
			if ($callback instanceof \Closure) {
				$reflection = new \ReflectionFunction($callback);
			}
			elseif (is_array($callback) && isset($callback[0], $callback[1]) && is_string($callback[1]) && method_exists($callback[0], $callback[1])) {
				$reflection = $this->reflectCallable($callback[0], $callback[1]);
			}
			else {
				return null;
			}
		}
		catch (\Throwable $e) {
			return null;
		}

		foreach ($reflection->getParameters() as $param) {
			if ($param->getName() === $name) {
				return $param;
			}
		}

		return null;
	}

	/**
	 * Message từ chối của lần kiểm tra quyền gần nhất trên request (Policy deny message).
	 */
	protected function lastAuthorizationMessage($request = null): ?string {
		return $this->requestStash($request ?? $this->resolveCurrentRequest(), $this->authorizationMessageKey())['message'] ?? null;
	}

	/**
	 * 'can:' bị Policy từ chối kèm lý do (Response::deny('...')) → coi là response 403 mang lý do đó, giống Laravel.
	 *
	 * Dùng cho trang front và REST. Trang admin và Ajax đã có phản hồi 403 riêng (khách ở trang admin
	 * còn phải được chuyển tới trang đăng nhập). Middleware đã chặn bằng response riêng thì giữ response đó.
	 */
	protected function rememberPolicyDenial($request = null): void {
		$request = $request ?? $this->resolveCurrentRequest();
		$reason  = $this->requestStash($request, $this->authorizationMessageKey())['reason'] ?? null;

		if ($reason !== null) {
			$this->rememberBlockedMiddlewareResponse($request, $this->makeDenialException(403, $reason));
		}
	}

	protected function authorizationMessageKey(): string {
		return '_' . $this->hookPrefix() . '_authorization_message';
	}

	/**
	 * Lỗi xảy ra khi Gate / Policy chạy (không phải kết quả "không có quyền").
	 *
	 * - WP_DEBUG: ném lại để dev thấy đúng nguyên nhân (Ignition / trang lỗi). Với 2 lỗi
	 *   hay gặp, giữ NGUYÊN loại lỗi (vẫn là \Error, không bị catch (\Exception) nuốt mất)
	 *   nhưng thêm gợi ý cách sửa vào đầu message (lỗi gốc giữ ở getPrevious()).
	 * - Production: ghi error_log, từ chối với message chung.
	 *
	 * @return array{0: bool, 1: ?string, 2: ?int}
	 */
	protected function handleAuthorizationError(\Throwable $e, string $ability, array $arguments = []): array {
		$this->reportToLaravel($e);

		if (defined('WP_DEBUG') && WP_DEBUG) {
			$hint = $this->authorizationErrorHint($e, $ability, $arguments);

			if ($hint !== null && $e instanceof \ArgumentCountError) {
				throw new \ArgumentCountError($hint . ' — ' . $e->getMessage(), 0, $e);
			}

			if ($hint !== null && $e instanceof \TypeError) {
				throw new \TypeError($hint . ' — ' . $e->getMessage(), 0, $e);
			}

			throw $e;
		}

		error_log(sprintf('[%s] can:%s error while calling Gate / Policy: %s in %s:%d', static::class, $ability, $e->getMessage(), $e->getFile(), $e->getLine()));

		return [false, null, null];
	}

	/**
	 * Gợi ý cách sửa cho lỗi Gate / Policy hay gặp, hoặc null.
	 */
	protected function authorizationErrorHint(\Throwable $e, string $ability, array $arguments): ?string {
		$classArgument = null;
		foreach ($arguments as $argument) {
			if (is_string($argument) && class_exists($argument)) {
				$classArgument = $argument;
				break;
			}
		}

		// ->can('view', Model::class): Gate bỏ tên class → Policy::view($user) thiếu đối số model.
		if ($e instanceof \ArgumentCountError && $classArgument !== null) {
			return sprintf(
				"can:%s was passed CLASS NAME [%s]: Gate drops the class name and calls Policy::%s(\$user) without a model. "
				. "Ability does not need a model → use viewAny / create, or declare ?Model \$model = null in the Policy. "
				. "Ability needs a specific model → pass the route parameter name: ->can('%s', 'user') and type-hint the action with Model (UsersModel \$user)",
				$ability, $classArgument, $ability, $ability
			);
		}

		// Tham số đầu (user) của Policy không nhận kiểu user hiện tại (vd: WPUsersModel từ fallback WordPress).
		if ($e instanceof \TypeError && str_contains($e->getMessage(), 'Argument #1')) {
			return sprintf(
				"can:%s: user type does not match the Policy's first parameter. In wp-admin / front-end, the user may be the WordPress "
				. "fallback model (e.g. WPUsersModel) → declare a union type, e.g. UsersModel|WPUsersModel \$user",
				$ability
			);
		}

		return null;
	}

	/**
	 * Mô tả ngắn 1 đối số của Gate để chẩn đoán: Model#id, 'chuỗi' (string), null...
	 */
	protected function describeAuthorizationArgument($argument): string {
		if ($argument === null) {
			return 'null';
		}

		if (is_object($argument)) {
			$key = method_exists($argument, 'getKey') ? $argument->getKey() : null;
			return get_class($argument) . ($key !== null ? '#' . $key : '');
		}

		if (is_string($argument)) {
			return class_exists($argument) ? $argument . ' (class)' : "'" . $argument . "' (string)";
		}

		return var_export($argument, true) . ' (' . get_debug_type($argument) . ')';
	}

	/*
	 * =====================================================================
	 * BLOCKED MIDDLEWARE RESPONSE
	 * =====================================================================
	 */

	/**
	 * Response mà middleware đã dùng để chặn route ở lần isPassedMiddleware() gần nhất
	 * (vd: redirect('/login'), back()->withErrors(...), response 403).
	 * null nếu route PASS hoặc middleware chỉ trả false / \WP_Error.
	 */
	protected function getBlockedMiddlewareResponse($request = null) {
		$request  = $request ?? $this->resolveCurrentRequest();
		$response = $this->requestStash($request, $this->blockedMiddlewareResponseKey());

		return is_object($response) ? $response : null;
	}

	/**
	 * Lý do middleware chặn, dạng exception (xem $runningInternalRestRequest).
	 */
	protected function blockedMiddlewareException($request): \Throwable {
		$response = $this->getBlockedMiddlewareResponse($request);

		if ($response instanceof \Throwable) {
			return $response;
		}

		return $response === null
			? $this->makeDenialException(403, $this->lastAuthorizationMessage($request) ?? 'This action is unauthorized.')
			: $this->responseException($response);
	}

	/**
	 * Response dùng để chặn (redirect, response()->json([...], 401)...) → exception cùng mã lỗi.
	 */
	protected function responseException($response): \Throwable {
		$status = (int)$this->getResponseStatusCode($response);
		$status = $status >= 400 ? $status : rest_authorization_required_code(); // Redirect không phải mã lỗi.

		return $this->makeDenialException($status, get_status_header_desc($status));
	}

	/**
	 * Khách chưa đăng nhập bị chặn ở wp-admin → chuyển tới trang đăng nhập như WordPress.
	 *
	 * Route chạy ở 'init', trước auth_redirect() của wp-admin/admin.php, nên wp_die(403) tại đây
	 * sẽ khiến WordPress không bao giờ kịp chuyển hướng. Người đã đăng nhập thiếu quyền vẫn nhận 403.
	 */
	protected function redirectGuestToLogin(): void {
		if (is_admin() && !wp_doing_ajax() && !$this->funcs->_wantsJson() && !is_user_logged_in()) {
			auth_redirect();
		}
	}

	/**
	 * Gửi response đã chặn route ra client. Trả về true nếu đã gửi.
	 *
	 * Nơi gọi nên exit ngay sau khi hàm trả true:
	 *
	 *     if (!$this->isPassedMiddleware($middlewares, $request, $args)) {
	 *         if ($this->sendBlockedMiddlewareResponse($request)) exit;
	 *         wp_die(...403...);
	 *     }
	 *
	 * Trả false (không gửi gì) khi:
	 * - không có response, hoặc header đã gửi;
	 * - response là redirect về CHÍNH URL đang truy cập (sẽ thành vòng lặp redirect vô hạn,
	 *   vd: back() khi không có trang trước, redirect()->refresh());
	 * - filter "{app}_send_blocked_middleware_response" trả false (tắt hẳn tính năng):
	 *       add_filter('{app}_send_blocked_middleware_response', '__return_false');
	 *
	 * Action "{app}_before_send_middleware_response" chạy ngay trước khi gửi:
	 * nếu session được lưu ở cuối request bằng cơ chế riêng, có thể lưu tại đây
	 * để flash data của withErrors() / with() không bị mất. Sau khi gửi, header
	 * (kể cả Set-Cookie) không thể thêm được nữa.
	 */
	protected function sendBlockedMiddlewareResponse($request = null): bool {
		$request  = $request ?? $this->resolveCurrentRequest();
		$response = $this->getBlockedMiddlewareResponse($request);

		if ($response === null || headers_sent()) {
			return false;
		}

		if ($this->isRedirectToCurrentUrl($response, $request)) {
			return false;
		}

		// Middleware của controller chặn sau khi header của middleware ở route đã được gửi.
		$this->dropMiddlewareCacheHeaders();

		if (
			function_exists('apply_filters')
			&& !apply_filters($this->hookPrefix() . '_send_blocked_middleware_response', true, $response, $request)
		) {
			return false;
		}

		if (function_exists('do_action')) {
			do_action($this->hookPrefix() . '_before_send_middleware_response', $response, $request);
		}

		// Middleware ném exception (abort(404), ValidationException...) hoặc Policy từ chối kèm mã HTTP / lý do.
		if ($response instanceof \Throwable) {
			$this->renderBlockingException($response);
		}

		return $this->sendHttpResponse($response);
	}

	/**
	 * Gửi mã trạng thái, header và nội dung của một Response. false = đối tượng này không phải Response.
	 */
	protected function sendHttpResponse($response): bool {
		// Response có send(): Symfony / Illuminate / Lite Response, RedirectResponse...
		// Symfony send(bool $flush = true) gọi fastcgi_finish_request(): cắt kết nối ngay,
		// mọi header / cookie gửi sau đó (vd: lưu session lúc shutdown) bị mất.
		// → truyền $flush = false khi có tham số này, để request kết thúc bình thường bằng exit.
		if (method_exists($response, 'send')) {
			// Như Laravel: bổ sung Content-Type còn thiếu. Nếu không, HTML gửi từ route REST mang Content-Type JSON mà WordPress đã đặt.
			if (method_exists($response, 'prepare')) {
				$response->prepare($this->resolveCurrentRequest());
			}

			$response->send(...$this->responseSendArgs($response));
			return true;
		}

		// \WP_HTTP_Response / \WP_REST_Response.
		$status = $this->getResponseStatusCode($response);
		if ($status === null) {
			return false;
		}

		function_exists('status_header') ? status_header($status) : http_response_code($status);

		if (method_exists($response, 'get_headers')) {
			$this->sendHeaders((array)$response->get_headers());
		}

		if (method_exists($response, 'get_data')) {
			$data = $response->get_data();
			if (is_scalar($data)) {
				echo $data;
			}
			elseif ($data !== null) {
				$this->sendHeaders(['Content-Type' => 'application/json; charset=utf-8']);
				echo function_exists('wp_json_encode') ? wp_json_encode($data) : json_encode($data);
			}
		}

		return true;
	}

	/**
	 * Ghi nhớ response chặn route. Chỉ giữ response ĐẦU TIÊN
	 * (AND dừng ở FAIL đầu tiên nên đó chính là lý do bị chặn).
	 */
	protected function rememberBlockedMiddlewareResponse($request, $res): void {
		if (!is_object($res) || $this->getResponseStatusCode($res) === null) {
			return;
		}

		if ($this->getBlockedMiddlewareResponse($request) !== null) {
			return;
		}

		$this->requestStash($request, $this->blockedMiddlewareResponseKey(), $res);
	}

	protected function forgetBlockedMiddlewareResponse($request): void {
		$this->requestStash($request, $this->blockedMiddlewareResponseKey(), null);
	}

	protected function blockedMiddlewareResponseKey(): string {
		return '_' . $this->hookPrefix() . '_blocked_middleware_response';
	}

	/**
	 * Response có phải redirect (3xx) về chính URL đang truy cập hay không.
	 * So sánh path + query (query không phân biệt thứ tự), bỏ qua scheme / host / dấu "/" cuối.
	 */
	protected function isRedirectToCurrentUrl($response, $request): bool {
		$status = $this->getResponseStatusCode($response);

		if ($status === null || $status < 300 || $status >= 400) {
			return false;
		}

		$target = null;

		if (method_exists($response, 'getTargetUrl')) {
			$target = $response->getTargetUrl();
		}
		elseif (isset($response->headers) && is_object($response->headers) && method_exists($response->headers, 'get')) {
			$target = $response->headers->get('Location');
		}
		elseif (method_exists($response, 'get_headers')) {
			$headers = array_change_key_case((array)$response->get_headers(), CASE_LOWER);
			$target  = $headers['location'] ?? null;
		}

		if (!is_string($target) || $target === '') {
			return false;
		}

		$current = (is_object($request) && method_exists($request, 'getRequestUri'))
			? (string)$request->getRequestUri()
			: (string)($_SERVER['REQUEST_URI'] ?? '');

		return $this->urlCompareKey($target) === $this->urlCompareKey($current);
	}

	/**
	 * Khoá so sánh URL: path (bỏ "/" cuối) + query đã sắp xếp.
	 */
	protected function urlCompareKey(string $url): string {
		$parts = parse_url($url);

		if ($parts === false) {
			return $url;
		}

		$path = rtrim($parts['path'] ?? '', '/');
		parse_str($parts['query'] ?? '', $query);
		ksort($query);

		return ($path === '' ? '/' : $path) . '?' . http_build_query($query);
	}

	/**
	 * Đối số cho $response->send(): [false] nếu send() có tham số $flush (Symfony 6.4+),
	 * ngược lại [] (Symfony cũ / Lite Response).
	 */
	protected function responseSendArgs($response): array {
		try {
			$parameters = (new \ReflectionMethod($response, 'send'))->getParameters();
		}
		catch (\Throwable $e) {
			return [];
		}

		return (isset($parameters[0]) && $parameters[0]->getName() === 'flush') ? [false] : [];
	}

	/*
	 * =====================================================================
	 * HTTP / REQUEST HELPERS
	 * =====================================================================
	 */

	/**
	 * Lấy HTTP status code từ response bất kỳ (duck-typing).
	 * Hỗ trợ Symfony / Illuminate / Lite Response, \WP_HTTP_Response, \WP_REST_Response.
	 */
	protected function getResponseStatusCode($res): ?int {
		if (!is_object($res)) {
			return null;
		}
		if ($res instanceof \Throwable) {
			return $this->blockingExceptionStatus($res);
		}
		if (method_exists($res, 'getStatusCode')) {
			return (int)$res->getStatusCode();
		}
		if (method_exists($res, 'get_status')) {
			return (int)$res->get_status();
		}
		if (method_exists($res, 'status')) {
			return (int)$res->status();
		}
		return null;
	}

	/**
	 * Gửi header nếu chưa gửi output.
	 */
	protected function sendHeaders(array $headers): void {
		if (empty($headers) || headers_sent()) {
			return;
		}

		foreach ($headers as $name => $value) {
			header($name . ': ' . (is_array($value) ? implode(', ', $value) : $value));
		}
	}

	/**
	 * Không lộ message exception nội bộ ra ngoài khi không bật WP_DEBUG.
	 */
	protected function safeErrorMessage(\Throwable $e): string {
		return (defined('WP_DEBUG') && WP_DEBUG) ? $e->getMessage() : 'Internal Server Error.';
	}

	/**
	 * Container / application của plugin hiện tại.
	 *
	 * Kiểm tra is_object trước: method_exists(null, ...) ném TypeError ở PHP 8.
	 */
	protected function currentApp() {
		return (is_object($this->funcs) && method_exists($this->funcs, '_getApplication'))
			? $this->funcs->_getApplication()
			: null;
	}

	/**
	 * Lấy request hiện tại: $this->request → container → Request::capture().
	 *
	 * Luôn ưu tiên $this->request: đây là request đã gắn session của plugin,
	 * nơi chứa flash data (errors, old input) của redirect()->withErrors().
	 */
	protected function resolveCurrentRequest() {
		if (!empty($this->request)) {
			return $this->request;
		}

		$app = $this->currentApp();

		if ($app && method_exists($app, 'bound') && method_exists($app, 'make') && $app->bound('request')) {
			return $app->make('request');
		}

		if (class_exists(Request::class) && method_exists(Request::class, 'capture')) {
			return Request::capture();
		}

		return null;
	}

	/**
	 * Đọc 1 "bag" của request (query / request / attributes) dưới dạng mảng.\
	 * Request không có bag → fallback superglobal đã wp_unslash() (WP luôn addslashes $_GET/$_POST).
	 */
	protected function requestBag($request, string $bag): array {
		if (
			$request
			&& isset($request->{$bag})
			&& is_object($request->{$bag})
			&& method_exists($request->{$bag}, 'all')
		) {
			return (array)$request->{$bag}->all();
		}

		switch ($bag) {
			case 'query':
				return wp_unslash($_GET);
			case 'request':
				return wp_unslash($_POST);
			default:
				return [];
		}
	}

	/**
	 * Lưu / đọc 1 giá trị trong vòng đời 1 request.
	 *
	 * - requestStash($request, $key)          → đọc (null nếu chưa có).
	 * - requestStash($request, $key, $value)  → ghi; $value = null là xoá.
	 *
	 * Dùng WeakMap theo request object: mỗi request có ngăn nhớ riêng, tự xoá khi
	 * request bị giải phóng (spl_object_id có thể bị tái sử dụng cho request mới →
	 * dùng nhầm dữ liệu của request cũ). Request không phải object → bộ nhớ tĩnh.
	 *
	 * KHÔNG ghi vào $request->attributes: response bị chặn giữ tham chiếu ngược tới
	 * request / session → attributes phình to, Debugbar / log dump request sẽ hết bộ nhớ;
	 * đồng thời attributes còn được dùng để bind param (requestBag('attributes')).
	 */
	protected function requestStash($request, string $key, ...$value) {
		static $store = null, $global = [];
		$store ??= new \WeakMap();

		$write = count($value) > 0;
		$value = $value[0] ?? null;

		if (!is_object($request)) {
			if (!$write) {
				return $global[$key] ?? null;
			}
			if ($value === null) {
				unset($global[$key]);
			}
			else {
				$global[$key] = $value;
			}
			return $value;
		}

		$memo = $store[$request] ?? [];

		if (!$write) {
			return $memo[$key] ?? null;
		}

		if ($value === null) {
			unset($memo[$key]);
		}
		else {
			$memo[$key] = $value;
		}
		$store[$request] = $memo;

		return $value;
	}

	/**
	 * Prefix "{app}" của plugin hiện tại = Funcs::_getAppShortName().
	 *
	 * Dùng cho tên action / filter VÀ key lưu dữ liệu theo request (requestStash()).
	 * Mỗi plugin tạo bằng composer create-project từ WPSP / WPSPLITE có app short name
	 * riêng → hook và key không đụng nhau giữa các plugin.
	 *
	 * Vì sao key cũng cần prefix: requestStash() dùng static WeakMap trong trait. Class
	 * dùng trait (BaseInstances) chỉ nạp 1 lần cho cả process dù nhiều plugin cùng require
	 * core → các plugin dùng CHUNG biến static đó. Thiếu prefix, plugin này sẽ đọc nhầm
	 * kết quả throttle / response bị chặn của plugin kia trên cùng request.
	 *
	 * Không có funcs (hiếm) → defaultHookPrefix() của từng bản.
	 */
	protected function hookPrefix(): string {
		return (is_object($this->funcs) && method_exists($this->funcs, '_getAppShortName'))
			? $this->funcs->_getAppShortName()
			: $this->defaultHookPrefix();
	}

	/*
	 * =====================================================================
	 * CALLBACK PREPARATION
	 * =====================================================================
	 */

	/**
	 * Chuẩn bị callback cho route trước khi thực thi.
	 *
	 * Hỗ trợ các dạng callback:
	 *
	 * - Closure
	 * - [ClassName::class, 'method']
	 *
	 * Nếu callback là Closure, hàm sẽ trả về nguyên bản.
	 * Nếu callback là mảng chứa tên class và method, một instance của class
	 * sẽ được khởi tạo bằng các tham số truyền vào thông qua `$constructParams`,
	 * sau đó trả về dưới dạng callable `[object, method]`.
	 *
	 * Ví dụ:
	 *
	 * prepareRouteCallback(function () {});
	 *
	 * prepareRouteCallback([
	 *     UserController::class,
	 *     'index'
	 * ]);
	 *
	 * Nếu callback không thuộc các định dạng được hỗ trợ,
	 * RuntimeException sẽ được ném ra.
	 *
	 * @param mixed $callback        Callback cần chuẩn hóa.
	 * @param array $constructParams Các tham số truyền vào constructor của class.
	 *
	 * @return callable Callback đã được chuẩn hóa và sẵn sàng để thực thi.
	 *
	 * @throws \RuntimeException Khi callback không hợp lệ.
	 */
	protected function prepareRouteCallback($callback, $constructParams = []) {
		if ($callback instanceof \Closure) {
			return $callback;
		}

		if (is_array($callback)) {
			$class = new $callback[0](...($constructParams ?? []));
			return [$class, $callback[1] ?? null];
		}

		throw new \RuntimeException("Invalid callback");
	}

	/**
	 * Chuẩn bị callback cho các function đặc biệt, ví dụ: add_menu_page(), add_action()...\
	 * Sử dụng hàm này khi cần gọi "Callback Dependencies Injection" trong các class callback của Route.\
	 * Ví dụ:
	 * - Route::get('/my-page', [MyClass::class, 'myMethod']);
	 *
	 * Lúc này myMethod được gọi với DI tự động.\
	 * Nhưng trong myMethod chúng ta lại muốn gọi tiếp method khác, ví dụ: $this->secondMethod()
	 * Nếu không sử dụng hàm này, thì secondMethod() sẽ không được "Dependencies Injection".
	 *
	 * Closure trả về nhận các đối số WordPress truyền vào (hook args) và map chúng
	 * vào signature của method. Params được build LÚC CLOSURE CHẠY (lazy) để lấy
	 * đúng request / route tại thời điểm WordPress thực sự gọi callback.
	 *
	 * $class có thể là instance hoặc tên class (tự khởi tạo qua container).
	 */
	protected function prepareCallbackFunction($method, $path, $fullPath, $class = null, $args = [], $requestPath = null): \Closure {
		return function(...$wpParams) use ($method, $path, $fullPath, $class, $args, $requestPath) {
			$requestPath = $requestPath ?? $this->request->getRequestUri();

			// Nếu truyền tên class thay vì instance, tự khởi tạo class với DI.
			$targetInstance = $class;
			if (is_string($class) && class_exists($class)) {
				$targetInstance = $this->containerMake($class);
			}

			// build callback [instance, method]
			$callback = [$targetInstance ?? $this, $method];

			if (!isset($args['route'])) {
				$args['route'] = $this->extraParams['route'] ?? null;
			}

			// build params
			$callParams = $this->buildParametersForCallable($callback, $path, $fullPath, $requestPath, $args, $wpParams);

			// call
			return $this->resolveAndCall($callback, $callParams);
		};
	}

	/*
	 * =====================================================================
	 * PARAM BINDING
	 * =====================================================================
	 */

	/**
	 * Build params for callable (route callback).\
	 * Hàm này xử lý rất nhiều trường hợp params của method, bao gồm:
	 * - Detect callback type
	 * - Reflection callback signature (có cache)
	 * - WordPress hook args (add_action / add_filter) theo signature
	 * - Regex route matching / Ajax route compatibility
	 * - Fallback param build khi route không match, hoặc route không có URL riêng (shortcode, block, widget, meta box, cột...)
	 * - Regex capture parsing (named + positional)
	 * - Request source aggregation (attributes, POST, GET), chỉ với route HTTP
	 * - Primitive param binding
	 * - Class param binding (Request, __wpspConstruct, enum, model binding nếu có)
	 * - Metadata injection
	 * - Request → route parameter bridging
	 *
	 * Thứ tự ưu tiên giá trị cho param PRIMITIVE (khi route match):
	 *   0) WP hook args → 1) $args truyền sẵn (đối số của shortcode, block, meta box...) → 2) named capture (?P<name>)
	 *   → 3) request attributes → 4) POST → 5) query string → 6) positional capture → 7) default value → null
	 *
	 * Request attributes, POST, query chỉ dùng cho route HTTP (RouteData::isHttp()): đối số của shortcode, block, meta box,
	 * cột, action, filter... do WordPress quyết định, nếu không thì "?content=..." trên URL thay được nội dung của shortcode.
	 *
	 * Param kiểu class: xem resolveClassParam() (khác nhau giữa CORE / LITE).
	 * Param kiểu class không được resolve tại đây → KHÔNG đưa vào $callParams,
	 * container / manual DI tự inject khi gọi. Param có attribute của Laravel (#[CurrentUser], #[Config]...) cũng vậy,
	 * xem contextualAttribute().
	 *
	 * Khác biệt có chủ đích giữa 2 nhánh:
	 * - Route KHÔNG match: params < meta < $args (args ghi đè).
	 * - Route match      : meta ghi đè; $args chỉ điền vào key chưa có (isset).
	 */
	protected function getCallParams($path, $fullPath, $requestPath, $callbackOrClass, $method = null, $args = [], $wpParams = []) {
		if ($callbackOrClass instanceof \Closure) {
			$method = null;
		}

		$args       = (array)$args;
		$parameters = $this->reflectCallable($callbackOrClass, $method)->getParameters();
		$hookArgs   = $this->mapHookArgs($parameters, (array)$wpParams);
		$route      = $args['route'] ?? null;
		$isHook     = $this->isHookRoute($route);

		// Tên của shortcode, block, widget, hook... không phải đường dẫn: [contact] đặt ở trang /contact/ không phải là route đang được truy cập.
		$hasUrl = !$route instanceof RouteData || $route->isHttp();

		// Xét class của route chứ không xét tên class: class của trang cũng gọi hàm này và có thể tên là OrderFilters.
		$isHookRunner = $this instanceof Actions\Actions || $this instanceof Filters\Filters;

		// Path đã là regex pattern (có thể chứa (?P<name>...)) → KHÔNG escape.
		$forceRegex = $args['route']->args['force_regex'] ?? false;
		$regexPath  = $this->funcs->_regexPath($fullPath, $forceRegex);
		$matches    = [];
		$passed     = false;

		// Route "Ajaxs" với method POST → so khớp action.
		if ($this instanceof Ajaxs\Ajaxs && $this->request->getMethod() === 'POST') {
			$passed = ($this->request->all()['action'] ?? null) === $fullPath;
		}

		// "Actions" / "Filters" không có request path (add_action / add_filter) → luôn coi như đang ở đúng path.
		if ($isHookRunner) {
			$requestPath = $fullPath;
		}

		if (($args['wpRestRequest'] ?? null) instanceof \WP_REST_Request) {
			$matches = $this->restRouteMatches($args['wpRestRequest'], $args['route'] ?? null, $regexPath);
			$passed  = true;
		}
		// Chỉ thực sự bind dữ liệu khi đang truy cập đúng "path" / "fullPath",
		// tránh thực thi code không cần thiết khi đang ở URL khác.
		elseif (
			!empty($regexPath)
			&& (
				$isHookRunner
				|| ($hasUrl && ($this->matchedRouteUri($route, $fullPath, $regexPath, $requestPath, $matches) !== null || $fullPath == $requestPath))
			)
		) {
			$passed = true;
		}

		$meta = [
			'path'            => $path,
			'path_regex'      => $this->funcs->_regexPath($path),
			'full_path'       => $fullPath,
			'full_path_regex' => $this->funcs->_regexPath($fullPath),
			'request_path'    => $requestPath,
		];

		$contextual = []; // Tên các param do attribute của Laravel quyết định giá trị.

		/*
		 * ----- Route KHÔNG khớp: primitive = giá trị mặc định hoặc null, class để container inject -----
		 */
		if (!$passed) {
			$callParams = [];

			foreach ($parameters as $param) {
				$name = $param->getName();

				// Hook args vẫn được dùng dù route không khớp.
				if (array_key_exists($name, $hookArgs)) {
					$callParams[$name] = $hookArgs[$name];
					continue;
				}

				if ($this->contextualAttribute($param)) {
					$contextual[$name] = true;
					continue;
				}

				// Đối số WordPress truyền cho cột, shortcode, meta box... là chuỗi hoặc số: đổi thành case của enum hoặc model.
				if (is_scalar($args[$name] ?? null)) {
					[$isBound, $value] = $this->resolveBoundParam($param, ['args' => $args]);
					if ($isBound) {
						$args[$name] = $value;
						continue;
					}
				}

				if ($enum = $this->backedEnumOf($param)) {
					$callParams[$name] = $this->resolveEnumParam($param, $enum, null);
					continue;
				}

				if ($className = $this->getClassFromType($param->getType())) {
					// $sources = null: route không khớp → không model binding.
					[$resolved, $value] = $this->resolveClassParam($param, $className, $method, null);
					if ($resolved) {
						$callParams[$name] = $value;
					}
					continue;
				}

				// ...$params: không có gì để nhận.
				if ($param->isVariadic()) {
					continue;
				}

				// Primitive → giá trị mặc định, không có thì NULL.
				$callParams[$name] = $param->isDefaultValueAvailable() ? $param->getDefaultValue() : null;
			}

			// Thứ tự ghi đè: params < meta < args. Phần dư hook args (variadic) nối vào cuối.
			return array_diff_key(array_merge($callParams, $meta, $args, $this->variadicHookArgs($hookArgs)), $contextual);
		}

		/*
		 * ----- Route khớp: bind đầy đủ -----
		 */
		// QUAN TRỌNG: request đã gắn session, không capture request mới.
		$baseRequest = $this->resolveCurrentRequest();

		$positional = $this->positionalCaptures($matches, $parameters); // Capture không có tên (1..n).

		// "route" không phải đối số của action: route có thể khai báo {route}.
		$sources = ['args' => array_diff_key($args, ['route' => true])] + $this->requestSources($matches, $baseRequest, $args['wpRestRequest'] ?? null);
		$named   = $sources['named'];

		if (($args['route'] ?? null) instanceof RouteData && !$args['route']->isHttp()) {
			unset($sources['attributes'], $sources['post'], $sources['query']);
		}

		$callParams = [];
		$posIndex   = 0;

		foreach ($parameters as $param) {
			$name = $param->getName();

			// 0) Hook args của WordPress luôn ưu tiên cao nhất.
			if (array_key_exists($name, $hookArgs)) {
				$callParams[$name] = $hookArgs[$name];
				continue;
			}

			// #[CurrentUser], #[Config]...: container lấy giá trị, không đọc từ request.
			// {user} trong đường dẫn vẫn được đổi thành model / enum như Laravel, cho #[RouteParameter] và $request->route('user').
			if ($attribute = $this->contextualAttribute($param)) {
				$contextual[$name] = $attribute;

				if (array_key_exists($name, $named)) {
					[$isBound, $value] = $this->resolveBoundParam($param, ['named' => $named]);
					if ($isBound) {
						$callParams[$name] = $value;
					}
				}
				continue;
			}

			// Param kiểu enum: đọc như primitive rồi đổi thành case tương ứng.
			if ($enum = $this->backedEnumOf($param)) {
				[$found, $value] = $this->routeInput($sources, $name);

				if (!$found && isset($positional[$posIndex])) {
					$value = $positional[$posIndex++];
				}

				$callParams[$name] = $this->resolveEnumParam($param, $enum, $value);
				continue;
			}

			// Param kiểu class: Request / __wpspConstruct / model binding, còn lại để container DI.
			if ($className = $this->getClassFromType($param->getType())) {
				[$resolved, $value] = $this->resolveClassParam($param, $className, $method, $sources, $isHook);
				if ($resolved) {
					$callParams[$name] = $value;
				}
				continue;
			}

			// 1-5) $args → named capture → request attributes → POST → query
			[$found, $value] = $this->routeInput($sources, $name);

			if (!$found) {
				// 6) Positional capture fallback
				if (isset($positional[$posIndex])) {
					$value = $positional[$posIndex++];
				}
				// 7) Default value from signature
				elseif ($param->isDefaultValueAvailable()) {
					$value = $param->getDefaultValue();
				}
				// ...$params không còn capture nào để nhận.
				elseif ($param->isVariadic()) {
					continue;
				}
				// else null
			}

			$callParams[$name] = $value;
		}

		// Meta luôn ghi đè.
		$callParams = array_merge($callParams, $meta);

		// Args chỉ bổ sung, không ghi đè giá trị đã có.
		foreach ($args as $argKey => $argValue) {
			if (!isset($callParams[$argKey])) {
				$callParams[$argKey] = $argValue;
			}
		}

		// Expose toàn bộ named captures (dù method không khai báo param cụ thể)
		// — giúp lấy được $routeParams['endpoint'] trong middleware hoặc log.
		foreach ($named as $k => $v) {
			if (!array_key_exists($k, $callParams)) {
				$callParams[$k] = $v;
			}
		}

		// Set parameters cho route.
		if (isset($args['route']) && $args['route'] instanceof RouteData) {
			$args['route']->parameters = $this->routeParametersFrom($callParams);
		}

		// Có mặt trong $callParams thì container dùng luôn giá trị đó, bỏ qua attribute.
		$routeParameters = array_intersect_key($callParams, $named);
		$callParams      = array_diff_key($callParams, $contextual);

		// #[RouteParameter('id')]: container đọc từ URL đang mở, còn rest_do_request() gọi route này từ một URL khác.
		foreach ($contextual as $name => $attribute) {
			if ($attribute->getName() === 'Illuminate\\Container\\Attributes\\RouteParameter') {
				$key = $attribute->newInstance()->parameter ?? $name;

				if (array_key_exists($key, $routeParameters)) {
					$callParams[$name] = $routeParameters[$key];
				}
			}
		}

		// Phần dư của hook args cho tham số variadic (key số → nối vào cuối).
		foreach ($this->variadicHookArgs($hookArgs) as $value) {
			$callParams[] = $value;
		}

		return $callParams;
	}

	/**
	 * Tham số lưu vào RouteData::$parameters (đọc lại bằng $request->route('id'),
	 * Debugbar, log...).
	 *
	 * Bỏ 'route' và object Request: Request giữ session, route resolver, container...
	 * Dump nó (print_r / var_export trong Debugbar collector) sẽ duyệt cả đồ thị object
	 * của plugin → chuỗi hàng GB → "Allowed memory size exhausted", trang load mãi.
	 */
	protected function routeParametersFrom(array $callParams): array {
		unset($callParams['route']);

		return array_filter($callParams, fn($value) => !($value instanceof Request));
	}

	/**
	 * Attribute của Laravel quyết định giá trị của param: #[CurrentUser], #[Config('app.name')], #[RouteParameter('id')]... (null = không có).
	 *
	 * Không được đọc giá trị của các param này từ request: nếu không, "?user=1" biến #[CurrentUser] $user thành tài khoản khác.
	 */
	protected function contextualAttribute(\ReflectionParameter $param): ?\ReflectionAttribute {
		$contract = 'Illuminate\\Contracts\\Container\\ContextualAttribute';

		return interface_exists($contract) ? ($param->getAttributes($contract, \ReflectionAttribute::IS_INSTANCEOF)[0] ?? null) : null;
	}

	/**
	 * Param nhận dữ liệu của request rồi đổi thành enum hoặc model.
	 *
	 * Không tìm thấy: $abort = true → gửi trang lỗi rồi dừng; false → ném exception cùng mã lỗi để nơi gọi chỉ chặn route này.
	 *
	 * @return array{0: bool, 1: mixed} [là enum / model?, giá trị].
	 */
	protected function resolveBoundParam(\ReflectionParameter $param, array $sources, bool $abort = true): array {
		if ($enum = $this->backedEnumOf($param)) {
			return [true, $this->resolveEnumParam($param, $enum, $this->routeInput($sources, $param->getName())[1], $abort)];
		}

		$className = $this->getClassFromType($param->getType());

		return $className ? $this->resolveModelParam($param, $className, $sources, $abort) : [false, null];
	}

	/**
	 * Tên enum của param nếu đó là enum có giá trị (enum Status: string), ngược lại null.
	 */
	protected function backedEnumOf(\ReflectionParameter $param): ?string {
		$className = $param->isVariadic() ? null : $this->getClassFromType($param->getType());

		return $className && is_a($className, \BackedEnum::class, true) ? $className : null;
	}

	/**
	 * Đổi dữ liệu của request thành case của enum, như Laravel.
	 *
	 * - Không có dữ liệu hoặc để trống ("?status="): giá trị mặc định của param, không có thì null.
	 * - Không khớp case nào: 404 ($abort: xem resolveBoundParam()).
	 */
	protected function resolveEnumParam(\ReflectionParameter $param, string $enum, $value, bool $abort = true) {
		if ($value instanceof $enum) {
			return $value;
		}

		if ($value === null || ($value === '' && $param->allowsNull()) || ($value === '' && $param->isDefaultValueAvailable())) {
			return $param->isDefaultValueAvailable() ? $param->getDefaultValue() : null;
		}

		$case = null;

		if (is_scalar($value)) {
			// Enum số chỉ nhận số nguyên: tryFrom('abc') ném TypeError.
			$isInt = (string)(new \ReflectionEnum($enum))->getBackingType() === 'int';
			$value = $isInt ? filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) : (string)$value;
			$case  = $value === null ? null : $enum::tryFrom($value);
		}

		if ($case === null) {
			$this->failDataNotFound($abort);
		}

		return $case;
	}

	/**
	 * Không có dữ liệu cho param của route ($abort: xem resolveBoundParam()).
	 */
	protected function failDataNotFound(bool $abort = true): void {
		$message = $this->funcs->_trans('Data not found.', [], true);

		if (!$abort) {
			throw $this->makeDenialException(404, $message);
		}

		$this->abortWithStatus($message, 404, '404 - Not Found');
	}

	/**
	 * Resolve 1 param kiểu class trong getCallParams().
	 *
	 * Thứ tự:
	 * 1) Đối số truyền sẵn đã đúng kiểu ($sources['args']) → dùng luôn. \WP_REST_Request nhận request REST đang xử lý,
	 *    dù tham số tên gì ($request, $wpRestRequest...); nếu để container tự tạo thì action nhận một request rỗng.
	 * 2) Request → request hiện tại (xem resolveRequestForType()).
	 * 3) Eloquent Model → model binding, chỉ khi route khớp ($sources !== null)
	 *    và chỉ ở bản có ORM (xem resolveModelParam()).
	 *    Action / filter ($isHook) không có dữ liệu của request để tìm model → giá trị mặc định hoặc null, xem invokeHook().
	 * 4) "__wpspConstruct" → tự khởi tạo class (xem injectConstructProperty()).
	 *
	 * Trong "__wpspConstruct", giá trị resolve được ở bước 1 / 2 / 3 cũng được gán
	 * thành property cùng tên, giống bước 4.
	 *
	 * @param array|null $sources Xem requestSources(), kèm 'args', khi route khớp; null khi không khớp.
	 *
	 * @return array{0: bool, 1: mixed} [đã resolve?, giá trị]. Chưa resolve → container / manual DI tự inject.
	 */
	protected function resolveClassParam(\ReflectionParameter $param, string $className, $method, ?array $sources, bool $isHook = false): array {
		$name        = $param->getName();
		$isConstruct = $method === '__wpspConstruct';

		// 1) Đối số truyền sẵn
		$given = $sources['args'][$name] ?? null;
		if (!$given instanceof $className && is_a($className, \WP_REST_Request::class, true)) {
			$given = $sources['args']['wpRestRequest'] ?? null;
		}
		if ($given instanceof $className) {
			if ($isConstruct) {
				$this->assignConstructProperty($name, $given, $className);
			}
			return [true, $given];
		}

		// 2) Request
		$request = $this->resolveRequestForType($className);
		if ($request !== null) {
			// Route khớp → FormRequest kiểm tra quyền và dữ liệu trước khi action chạy.
			if ($sources !== null) {
				$this->validateFormRequest($request);
			}

			if ($isConstruct) {
				$this->assignConstructProperty($name, $request, $className);
			}
			return [true, $request];
		}

		// 3) Model binding
		if ($sources !== null) {
			[$isModel, $model] = $isHook
				? [$this->isBindableModel($className), $param->isDefaultValueAvailable() ? $param->getDefaultValue() : null]
				: $this->resolveModelParam($param, $className, $sources);
			if ($isModel) {
				if ($isConstruct && is_object($model)) {
					$this->assignConstructProperty($name, $model, $className);
				}
				return [true, $model];
			}
		}

		// 4) __wpspConstruct
		if ($isConstruct && class_exists($className)) {
			$instance = $this->injectConstructProperty($name, $className);
			if ($instance !== null) {
				return [true, $instance];
			}
		}

		return [false, null];
	}

	/**
	 * Khởi tạo service cho tham số của __wpspConstruct và gán thành property.
	 *
	 * - Khởi tạo lỗi  → log, trả null để container / manual DI làm fallback.
	 * - Gán lỗi       → lỗi khai báo của dev: WP_DEBUG thì ném lại, ngược lại log.
	 *
	 * @return object|null Instance đã tạo, hoặc null nếu khởi tạo thất bại.
	 */
	protected function injectConstructProperty(string $name, string $className) {
		if ($name === '' || !class_exists($className)) {
			return null;
		}

		try {
			$instance = new $className($this->mainPath, $this->rootNamespace, $this->prefixEnv, $this->extraParams);
		}
		catch (\Throwable $e) {
			$this->handleInjectionError($e, $className, $name, false);
			return null;
		}

		$this->assignConstructProperty($name, $instance, $className);

		return $instance;
	}

	/**
	 * Gán giá trị thành property trong __wpspConstruct.
	 * Gán lỗi = lỗi khai báo của dev → WP_DEBUG thì ném lại, ngược lại log.
	 */
	protected function assignConstructProperty(string $name, $value, string $className): void {
		try {
			$this->assignInjectedProperty($name, $value);
		}
		catch (\Throwable $e) {
			$this->handleInjectionError($e, $className, $name, true);
		}
	}

	/**
	 * Gán property được inject, hỗ trợ private / protected / readonly
	 * khai báo ở bất kỳ class nào trong hierarchy.
	 *
	 * Cách làm: tìm class khai báo property (đi ngược lên parent), rồi bind
	 * closure vào scope của class đó để có quyền ghi private/readonly.
	 * Property static → bỏ qua. Không khai báo → dynamic property.
	 */
	protected function assignInjectedProperty(string $name, $value): void {
		$declaringClass = null;
		$ref            = new \ReflectionClass($this);

		do {
			if ($ref->hasProperty($name)) {
				$prop = $ref->getProperty($name);
				if ($prop->isStatic()) return;
				if ($prop->getDeclaringClass()->getName() === $ref->getName()) {
					$declaringClass = $ref->getName();
					break;
				}
			}
		}
		while ($ref = $ref->getParentClass());

		if ($declaringClass === null) {
			$this->{$name} = $value; // không khai báo → dynamic property như cũ
			return;
		}

		\Closure::bind(function($n, $v) {
			$this->{$n} = $v;
		}, $this, $declaringClass)($name, $value);
	}

	/**
	 * Xử lý lỗi auto-inject trong __wpspConstruct.
	 *
	 * - $rethrow + WP_DEBUG → ném LogicException (giữ exception gốc qua $previous).
	 * - Còn lại             → log (logger 'log' của container nếu có, ngược lại error_log)
	 *                         + action "{app}_injection_failed".
	 */
	protected function handleInjectionError(\Throwable $e, string $className, string $name, bool $rethrow): void {
		$message = sprintf(
			'[%s] Can not inject [%s] into property $%s: %s',
			static::class, $className, $name, $e->getMessage()
		);

		if ($rethrow && defined('WP_DEBUG') && WP_DEBUG) {
			throw new \LogicException($message, 0, $e);
		}

		$this->logError($message, ['exception' => $e]);

		// Hook cho plugin tự xử lý (Sentry, Query Monitor...).
		if (function_exists('do_action')) {
			do_action($this->hookPrefix() . '_injection_failed', $className, $name, $e, $this);
		}
	}

	/**
	 * Ghi log lỗi: logger 'log' của container nếu có, ngược lại error_log.
	 */
	protected function logError(string $message, array $context = []): void {
		try {
			$app = $this->currentApp();

			if ($app && method_exists($app, 'bound') && method_exists($app, 'make') && $app->bound('log')) {
				$app->make('log')->error($message, $context);
				return;
			}
		}
		catch (\Throwable $logError) {
		}

		error_log($message);
	}

	/*
	 * =====================================================================
	 * WORDPRESS HOOK ARGS
	 * =====================================================================
	 */

	/**
	 * Map đối số WordPress hook (add_action / add_filter) vào signature theo thứ tự.
	 *
	 * - Param không type / type builtin → nhận đối số hiện tại.
	 * - Param type class → chỉ nhận nếu đối số là instance của class đó (vd: \WP_Post $post),
	 *   ngược lại để DI (vd: TestService $service, Request $request) và KHÔNG tiêu thụ đối số.
	 * - Param nullable nhận được null từ WP → nhận null.
	 * - Param variadic → nhận toàn bộ phần còn lại (key số).
	 * - Param có attribute của Laravel (#[CurrentUser]...) → để DI, KHÔNG tiêu thụ đối số.
	 *
	 * Nhờ vậy cả 2 cách viết đều đúng:
	 * - updatePost($post_id, $post, $update, Request $request, TestService $testService)
	 * - updatePost(TestService $testService, $post_id, \WP_Post $post, $update, Request $request)
	 *
	 * do_action() gọi KHÔNG có đối số (hook trang admin của add_menu_page(),
	 * wp_ajax_*, template_redirect...) vẫn truyền '' cho callback. '' đơn lẻ này
	 * được coi là "không có hook args", TRỪ route Filters
	 * (apply_filters('x', '') là giá trị thật cần giữ).
	 *
	 * @param \ReflectionParameter[] $parameters
	 *
	 * @return array<string|int, mixed>
	 */
	protected function mapHookArgs(array $parameters, array $wpParams): array {
		if (empty($wpParams)) {
			return [];
		}

		$wpParams = array_values($wpParams);

		if ($this->isWpEmptyHookPlaceholder($wpParams)) {
			return [];
		}

		$total  = count($wpParams);
		$mapped = [];
		$i      = 0;

		foreach ($parameters as $param) {
			if ($i >= $total) {
				break;
			}

			if ($this->contextualAttribute($param)) {
				continue;
			}

			if ($param->isVariadic()) {
				foreach (array_slice($wpParams, $i) as $rest) {
					$mapped[] = $rest;
				}
				break;
			}

			$value     = $wpParams[$i];
			$className = $this->getClassFromType($param->getType());

			if ($className !== null) {
				if ($value instanceof $className || ($value === null && $param->allowsNull())) {
					$mapped[$param->getName()] = $value;
					$i++;
				}
				continue;
			}

			$mapped[$param->getName()] = $value;
			$i++;
		}

		return $mapped;
	}

	/**
	 * [''] là placeholder WordPress tự thêm khi do_action() không có đối số
	 * (WP_Hook: `if (empty($arg)) $arg[] = '';`). Không áp dụng cho route Filters.
	 */
	protected function isWpEmptyHookPlaceholder(array $wpParams): bool {
		return count($wpParams) === 1
			&& $wpParams[0] === ''
			&& !$this instanceof Filters\Filters;
	}

	/**
	 * Phần hook args dành cho tham số variadic (các key dạng số).
	 */
	protected function variadicHookArgs(array $hookArgs): array {
		return array_values(array_filter($hookArgs, 'is_int', ARRAY_FILTER_USE_KEY));
	}

	/**
	 * Gộp hook args của WordPress vào $callParams theo signature của callback.
	 */
	protected function withHookArgs($callback, array $callParams, array $wpParams): array {
		if (empty($wpParams)) {
			return $callParams;
		}

		try {
			$reflection = $this->reflectCallable($callback);
		}
		catch (\Throwable $e) {
			return $callParams;
		}

		return array_merge($callParams, $this->mapHookArgs($reflection->getParameters(), $wpParams));
	}

	/*
	 * =====================================================================
	 * ROUTE / REFLECTION
	 * =====================================================================
	 */

	/**
	 * Đưa route hiện tại vào request để callback có thể gọi $request->route('id').\
	 * Ví dụ:
	 * - /wpsp/posts/{id}
	 *
	 * Trong callback có thể gọi:
	 *
	 * protected function posts(Request \$request) {\
	 * ㅤ\$id = $request->route('id');\
	 * }
	 */
	protected function setRouteResolver() {
		$route = $this->funcs->_getRouteManager()->currentRoute() ?? null;

		if (!$route || !in_array($route->type, ['AdminPages', 'Apis', 'Ajaxs', 'FrontPages', 'RewriteFrontPages'])) {
			return;
		}

		if (!method_exists($this->request, 'setRouteResolver')) {
			return;
		}

		$requestMethod = strtoupper($this->request->getMethod());

		// HEAD dùng chung route GET.
		if ($requestMethod !== strtoupper($route->method) && !($requestMethod === 'HEAD' && strtoupper($route->method) === 'GET')) {
			return;
		}

		$fullPath    = $route->fullPath;
		$regexPath   = $this->funcs->_regexPath($fullPath, $route->args['force_regex'] ?? false);
		$requestPath = empty($regexPath) ? null : $this->matchedRouteUri($route, $fullPath, $regexPath, $this->request->getRequestUri());

		if ($requestPath === null) {
			return;
		}

		if (
			$this->funcs->_pregMatch('/' . $route->fullPathRegex . '/iu', $requestPath)
			|| $this->funcs->_pregMatch('/' . $fullPath . '/iu', $requestPath)
			|| $this->funcs->_pregMatch($route->fullPathRegex, $requestPath)
		) {
			$this->request->setRouteResolver(fn() => $route);
			$this->setRouterCurrentRoute($route);
		}
	}

	/**
	 * Reflection cho callable, cache theo Class::method (Closure không cache được).
	 */
	protected function reflectCallable($callbackOrClass, $method = null): \ReflectionFunctionAbstract {
		static $cache = [];

		if ($callbackOrClass instanceof \Closure) {
			return new \ReflectionFunction($callbackOrClass);
		}

		if (is_array($callbackOrClass)) {
			$method          = $callbackOrClass[1] ?? $method;
			$callbackOrClass = $callbackOrClass[0];
		}

		$class = is_object($callbackOrClass) ? get_class($callbackOrClass) : $callbackOrClass;

		return $cache[$class . '::' . $method] ??= new \ReflectionMethod($class, $method);
	}

	/**
	 * Lấy tên class từ một ReflectionType.
	 *
	 * Chỉ các kiểu đối tượng (class/interface) mới được trả về. Các kiểu
	 * dựng sẵn của PHP như string, int, bool, float, array... sẽ bị bỏ qua.
	 * Đối với Union Type, hàm sẽ trả về class đầu tiên tìm thấy.
	 *
	 * Ví dụ:
	 * - LoggerInterface      => "LoggerInterface"
	 * - string               => null
	 * - Logger|NullLogger    => "Logger"
	 */
	protected function getClassFromType(?\ReflectionType $type): ?string {
		if ($type instanceof \ReflectionNamedType) {
			return $type->isBuiltin() ? null : $type->getName();
		}

		if ($type instanceof \ReflectionUnionType) {
			foreach ($type->getTypes() as $t) {
				if ($t instanceof \ReflectionNamedType && !$t->isBuiltin()) {
					return $t->getName();
				}
			}
		}

		return null;
	}

	/*
	 * =====================================================================
	 * GIÁ TRỊ TRẢ VỀ CỦA ACTION
	 * ---------------------------------------------------------------------
	 * Trang rewrite, trang front, Ajax → sendReturnedResponse()
	 * REST API                         → restResult()
	 * Trang quản trị                   → handleAdminActionResult()
	 * =====================================================================
	 */

	/**
	 * Giá trị mà action của trang quản trị trả về:
	 * - Response (chuyển trang, JSON, tải tệp...) → gửi đi thay cho trang rồi dừng, kể cả khi khung wp-admin đã được in.
	 * - View hoặc chuỗi → in vào trang, chỉ khi action đang in nội dung trang ($print).
	 */
	protected function handleAdminActionResult($result, bool $print = false): void {
		if ($this->isReturnedResponse($result)) {
			$this->discardOutput();
			$this->sendReturnedResponse($result);
		}
		elseif ($print) {
			echo $this->runAction(fn() => $this->returnedHtml($result));
		}
	}

	/**
	 * Bỏ nội dung đã in nhưng chưa gửi, để không lẫn vào Response sắp gửi.
	 */
	protected function discardOutput(): void {
		while (!headers_sent() && ob_get_level() > 0 && @ob_end_clean());
	}

	/**
	 * Để WordPress gửi $rest như mọi kết quả REST (mã trạng thái, header, CORS...), riêng phần nội dung do $send tự in:
	 * HTML, tệp... không được chuyển thành JSON.
	 */
	protected function serveRestContent(\WP_REST_Response $rest, callable $send): \WP_REST_Response {
		add_filter('rest_pre_serve_request', function($served, $result) use ($rest, $send) {
			if ($served || $result !== $rest) {
				return $served;
			}

			// 304: trình duyệt đã có nội dung.
			if ($rest->get_status() !== 304) {
				$send();
			}
			return true;
		}, 10, 2);

		return $rest;
	}

	/*
	 * =====================================================================
	 * RESOLVE & CALL
	 * =====================================================================
	 */

	/**
	 * Trả về Closure chứa callback đã được resolve Dependency Injection.
	 */
	protected function resolveCallback($callback, $callParams = []) {
		return $this->resolveAndCall($callback, $callParams, false);
	}

	/**
	 * Call callback với Dependency Injection.\
	 * "callParams" có thể được chuẩn bị bằng method getCallParams().
	 *
	 * - $call = true : gọi ngay, trả kết quả callback.
	 * - $call = false: trả Closure để WordPress gọi sau (add_menu_page, add_action...).
	 *   Closure này nhận hook args của WordPress và map vào signature.
	 *
	 * Ngữ cảnh container được gắn ngay (giữ hành vi cũ) VÀ gắn lại tại thời điểm
	 * callback thực sự chạy, vì giữa 2 thời điểm đó plugin khác có thể đã chạy.
	 */
	protected function resolveAndCall($callback, $callParams = [], $call = true, $method = null) {
		// Set route resolver.
//		$this->setRouteResolver();

		$this->bindContainerContext();

		if (!$call) {
			return function(...$wpParams) use ($callback, $callParams) {
				return $this->invokeHook($callback, $this->withHookArgs($callback, (array)$callParams, $wpParams), $wpParams);
			};
		}

		return $this->invokeResolved($callback, (array)$callParams);
	}

	/**
	 * Gắn ngữ cảnh container, kiểm tra controller middleware (Policy...) rồi gọi callback với DI.
	 */
	protected function invokeResolved($callback, array $callParams) {
		$this->bindContainerContext();

		$route = $this->routeOfAction($callback, $callParams);

		$this->sendMiddlewareHeaders($route);
		$this->authorizeControllerAction($callback, $callParams);
		$this->sendMiddlewareHeaders($route); // Middleware của controller.

		if ($route?->isHttp() && ($param = $this->missingParam($callback, $callParams))) {
			$this->abortMissingParam($param);
		}

		return $this->runAction(function() use ($callback, $callParams, $route) {
			$params = $this->paramsForContainerCall($callback, $callParams);

			return $this->precognitionResponse($route, $callback, $params) ?? $this->callWithContainer($callback, $params);
		});
	}

	/**
	 * Gọi action của Route::action() / Route::filter() với các đối số WordPress truyền vào hook.
	 *
	 * Action có param bắt buộc kiểu enum / model mà hook không truyền vào thì không thể chạy: bỏ qua riêng action này rồi ghi log.
	 * Hook có thể chạy trên mọi trang, để TypeError hoặc gửi trang 404 thì các trang không liên quan cũng hỏng.
	 * Bỏ qua filter = trả về nguyên giá trị đang lọc.
	 */
	protected function invokeHook($callback, array $callParams, array $wpParams) {
		static $logged = [];

		$route = $callParams['route'] ?? null;
		$param = $this->isHookRoute($route) ? $this->missingParam($callback, $callParams, true) : null;

		if ($param === null) {
			return $this->invokeResolved($callback, $callParams);
		}

		$message = 'Skipped the "' . $route->fullPath . '" ' . $route->method . '. ' . $this->describeMissingParam($param);

		// Một hook có thể chạy hàng trăm lần trên một trang.
		if (!isset($logged[$message])) {
			$logged[$message] = true;
			$this->logError($message);
		}

		return $wpParams[0] ?? null;
	}

	/**
	 * Route::action() / Route::filter(), khai báo ở tệp route nào cũng vậy.
	 */
	protected function isHookRoute($route): bool {
		return $route instanceof RouteData && in_array($route->method, ['action', 'filter'], true);
	}

	/**
	 * Param bắt buộc của $callback không có giá trị trong $callParams (null, chắc chắn TypeError khi gọi), hoặc null nếu đủ cả.
	 *
	 * Param không có mặt trong $callParams do container tạo nên không tính là thiếu.
	 *
	 * @param bool $boundOnly Chỉ xét param kiểu enum / model.
	 */
	protected function missingParam($callback, array $callParams, bool $boundOnly = false): ?\ReflectionParameter {
		foreach ($this->reflectCallable($callback)->getParameters() as $param) {
			$name = $param->getName();

			if (
				array_key_exists($name, $callParams) && $callParams[$name] === null
				&& !$param->allowsNull()
				&& (!$boundOnly || $this->getClassFromType($param->getType()))
			) {
				return $param;
			}
		}

		return null;
	}

	/**
	 * URL thiếu tham số bắt buộc của action, vd: "?page=orders" với show(Order $order) → 404, như khi không tìm thấy model.
	 */
	protected function abortMissingParam(\ReflectionParameter $param): void {
		$message = $this->funcs->_trans('Data not found.', [], true);

		// Thường gặp khi đang viết code: tên param khác với tên trong đường dẫn.
		if (defined('WP_DEBUG') && WP_DEBUG) {
			$message .= ' ' . $this->describeMissingParam($param);
		}

		$this->abortWithStatus($message, 404, '404 - Not Found');
	}

	protected function describeMissingParam(\ReflectionParameter $param): string {
		$function = $param->getDeclaringFunction();
		$name     = $function instanceof \ReflectionMethod
			? $function->class . '::' . $function->name . '()'
			: 'the closure at ' . $function->getFileName() . ':' . $function->getStartLine();

		return 'Missing value for the required parameter $' . $param->getName() . ' of ' . $name . '.';
	}

	/**
	 * Route mà $callback chính là action của nó, null = callback khác (method vòng đời của page class, hook...).
	 */
	protected function routeOfAction($callback, array $callParams): ?RouteData {
		$route = $callParams['route'] ?? null;

		if (!$route instanceof RouteData) {
			return null;
		}

		$isAction = $callback instanceof \Closure
			? $callback === $route->callback
			: is_array($callback) && is_array($route->callback) && isset($callback[1]) && $callback[1] === ($route->callback[1] ?? null);

		return $isAction ? $route : null;
	}

	/**
	 * Chạy code của action (hoặc của view mà action trả về) và gửi đúng trang lỗi cho các exception đã biết.
	 */
	protected function runAction(\Closure $action) {
		if ($this->runningInternalRestRequest) {
			return $this->runInternalAction($action);
		}

		try {
			return $action();
		}
		catch (\Throwable $e) {
			$this->renderActionException($e);

			$this->dropMiddlewareCacheHeaders();

			// Lỗi ném ra ngoài chỉ tới log PHP (tắt debug) hoặc trang lỗi (bật debug) → báo cho Laravel tại đây.
			$this->reportToLaravel($e);

			throw $e;
		}
	}

	/**
	 * Chạy controller middleware của page class ngay trước ACTION của route.
	 *
	 * Controller middleware được khai báo trong page class, thường ở customProperties():
	 * - $this->authorizeResource(UsersModel::class, 'user');   (AuthorizesRequests)
	 *       index → can:viewAny,UsersModel   show → can:view,user      create / store → can:create,UsersModel
	 *       edit / update → can:update,user  destroy → can:delete,user
	 * - $this->middleware('can:update,user')->only('edit', 'update');   (InstanceMiddlewareTrait)
	 * - implements HasMiddleware + public static function middleware(): array   (Laravel 11+)
	 * - #[Middleware('auth')], #[Authorize('update', 'user')] trên class hoặc method   (Laravel 13)
	 *
	 * Chỉ áp dụng khi method đang gọi CHÍNH LÀ action của route (RouteData::$callback[1]),
	 * vd: 'show', 'update', hoặc 'index' khi trang admin render. Các method vòng đời
	 * (__wpspConstruct, customProperties, init, matchedCurrentAccess...) không bị chặn.
	 *
	 * Tham số model ('user') lấy từ $callParams đã bind (model binding của action).
	 * Bị từ chối → gửi response middleware (nếu có) hoặc dừng với 403 + message của Policy.
	 */
	protected function authorizeControllerAction($callback, array $callParams): void {
		if (!is_array($callback) || !is_object($callback[0] ?? null) || !is_string($callback[1] ?? null)) {
			return;
		}

		[$instance, $method] = $callback;
		$route = $callParams['route'] ?? null;

		if (!$route instanceof RouteData || !is_array($route->callback) || ($route->callback[1] ?? null) !== $method) {
			return;
		}

		$middlewares = $this->instanceMiddlewareFor($instance, $method);

		if (empty($middlewares)) {
			return;
		}

		$request = $this->resolveCurrentRequest();

		// Đã kiểm tra (và PASS) sớm bằng authorizeRouteActionEarly() trong request này → không chạy Policy lần 2.
		$authorizedKey = '_' . $this->hookPrefix() . '_instance_authorized.' . spl_object_id($route) . '.' . $method;

		// Route REST luôn kiểm tra lại: rest_do_request() và /batch/v1 gọi cùng một route nhiều lần với tham số khác nhau.
		if (!isset($callParams['wpRestRequest']) && $this->requestStash($request, $authorizedKey)) {
			return;
		}

		// 1 block AND: mọi controller middleware áp cho action đều phải PASS.
		// Gọi sớm (authorizeRouteActionEarly()) chưa có params đã bind → lấy tham số từ URL.
		$args = array_intersect_key($callParams, ['route' => 1, 'wpRestRequest' => 1]);

		if (empty($callParams['early'])) {
			$args['parameters'] = $callParams;
		}

		if ($this->isPassedMiddleware([$middlewares], $request, $args)) {
			$this->requestStash($request, $authorizedKey, true);
			return;
		}

		if ($this->runningInternalRestRequest) {
			throw $this->blockedMiddlewareException($request);
		}

		if ($this->sendBlockedMiddlewareResponse($request)) {
			exit;
		}

		$this->redirectGuestToLogin();

		$this->abortWithStatus(
			$this->lastAuthorizationMessage($request) ?? 'This action is unauthorized.',
			403,
			'403 - Forbidden'
		);
	}

	/**
	 * Kiểm tra controller middleware (authorizeResource(), $this->middleware(), HasMiddleware)
	 * của action route SỚM, trước khi WordPress in giao diện.
	 *
	 * Vì sao: action "index" của AdminPages được gọi trong callback render của add_menu_page(),
	 * lúc header wp-admin đã in ra. wp_die() khi đó chỉ in message bên trong giao diện wp-admin
	 * (WordPress bỏ khung HTML lỗi khi did_action('admin_head')). Gọi hàm này ngay sau khi tạo
	 * instance page (AdminPages, nhánh "init") để bị từ chối thì ra trang lỗi đầy đủ.
	 *
	 *     $callback = $this->prepareRouteCallback($callback, $constructParams);
	 *     if (đang truy cập đúng trang này) {
	 *         $this->authorizeRouteActionEarly($callback[0], $route);
	 *     }
	 *
	 * PASS → được ghi nhớ, lần gọi action thật không chạy Policy lần nữa.
	 * Tham số route lấy từ URL (named capture / query / POST), chưa có params đã bind của action.
	 */
	public function authorizeRouteActionEarly($instance, $route, ?string $method = null): void {
		if (!is_object($instance) || !$route instanceof RouteData) {
			return;
		}

		$method ??= (is_array($route->callback) && is_string($route->callback[1] ?? null)) ? $route->callback[1] : null;

		// Khi action chạy thì WordPress đã in khung wp-admin, không gửi header được nữa.
		$this->sendMiddlewareHeaders($route);

		if ($method === null) {
			return;
		}

		$this->authorizeControllerAction([$instance, $method], ['route' => $route, 'early' => true]);
		$this->sendMiddlewareHeaders($route);
	}

	/**
	 * Danh sách controller middleware của $instance áp cho $method.
	 *
	 * - getMiddleware(): [['middleware' => ..., 'options' => ['only' => [...], 'except' => [...]]], ...]
	 *   (Illuminate\Routing\Controller / InstanceMiddlewareTrait).
	 * - HasMiddleware: static middleware() trả Middleware (->only() / ->except()), string hoặc Closure.
	 * - Attribute #[Middleware], #[Authorize] (class con của #[Middleware]) trên class và method.
	 */
	protected function instanceMiddlewareFor($instance, string $method): array {
		$result = [];

		if (method_exists($instance, 'getMiddleware')) {
			foreach ((array)$instance->getMiddleware() as $entry) {
				if (is_array($entry) && array_key_exists('middleware', $entry)
					&& $this->middlewareAppliesTo((array)($entry['options'] ?? []), $method)) {
					$result[] = $entry['middleware'];
				}
			}
		}

		if (is_a($instance, 'Illuminate\\Routing\\Controllers\\HasMiddleware')) {
			foreach ((array)$instance::middleware() as $middleware) {
				if (is_object($middleware) && !$middleware instanceof \Closure && property_exists($middleware, 'middleware')) {
					$options = array_filter(['only' => $middleware->only ?? null, 'except' => $middleware->except ?? null], fn($v) => $v !== null);
					if ($this->middlewareAppliesTo($options, $method)) {
						$items = $middleware->middleware;

						// new Middleware(['can:a', 'can:b']): mỗi phần tử là một middleware.
						if (is_array($items) && !array_key_exists('relation', $items) && !$this->isClassMethodLeaf($items)) {
							array_push($result, ...array_values($items));
						}
						else {
							$result[] = $items;
						}
					}
				}
				else {
					$result[] = $middleware;
				}
			}
		}

		return array_merge($result, $this->controllerAttributes($instance, $method, 'Illuminate\\Routing\\Attributes\\Controllers\\Middleware'));
	}

	/**
	 * Middleware ghi trong các attribute $attribute áp cho $method: của class (class cha trước), rồi tới của method.
	 */
	protected function controllerAttributes($class, string $method, string $attribute): array {
		if (!class_exists($attribute) || !method_exists($class, $method)) {
			return [];
		}

		$targets = [new \ReflectionMethod($class, $method)];

		for ($reflection = new \ReflectionClass($class); $reflection; $reflection = $reflection->getParentClass()) {
			array_unshift($targets, $reflection);
		}

		$result = [];

		foreach ($targets as $target) {
			foreach ($target->getAttributes($attribute, \ReflectionAttribute::IS_INSTANCEOF) as $item) {
				$item = $item->newInstance();

				if ($this->middlewareAppliesTo(['only' => $item->only, 'except' => $item->except], $method)) {
					$result[] = $item->middleware;
				}
			}
		}

		return $result;
	}

	/**
	 * Kiểm tra options only / except của controller middleware.
	 */
	protected function middlewareAppliesTo(array $options, string $method): bool {
		if (isset($options['only']) && !in_array($method, (array)$options['only'], true)) {
			return false;
		}

		if (isset($options['except']) && in_array($method, (array)$options['except'], true)) {
			return false;
		}

		return true;
	}

	/**
	 * Container kiểu Laravel (BoundMethod) nối MỌI param thừa (array_values) vào cuối
	 * danh sách đối số. Với method thường, PHP bỏ qua đối số thừa nên vô hại. Nhưng
	 * với method có tham số variadic (...$rest), $rest sẽ nhận cả path, full_path, route...
	 *
	 * Chỉ với callback CÓ variadic: giữ key là tên param của callback và key số
	 * (hook args cho variadic), bỏ các key chuỗi thừa. Callback khác giữ nguyên.
	 */
	protected function paramsForContainerCall($callback, array $callParams): array {
		try {
			$parameters = $this->reflectCallable($callback)->getParameters();
		}
		catch (\Throwable $e) {
			return $callParams;
		}

		$hasVariadic = false;
		$names       = [];

		foreach ($parameters as $param) {
			$names[$param->getName()] = true;
			if ($param->isVariadic()) {
				$hasVariadic = true;
			}
		}

		if (!$hasVariadic) {
			return $callParams;
		}

		return array_filter($callParams, fn($k) => is_int($k) || isset($names[$k]), ARRAY_FILTER_USE_KEY);
	}

	/**
	 * Trả về callback với Dependency Injection.\
	 * Tự động hoàn toàn.
	 */
	protected function autoResolveCallback($path, $fullPath, $requestPath, $callbackOrClass, $method = null, $args = []) {
		return $this->autoResolveAndCall($path, $fullPath, $requestPath, $callbackOrClass, $method, $args, false);
	}

	/**
	 * Gọi callback với Dependency Injection.\
	 * Tự động hoàn toàn.
	 */
	protected function autoResolveAndCall($path, $fullPath, $requestPath, $callbackOrClass, $method = null, $args = [], $call = true) {
		$class  = is_array($callbackOrClass) ? $callbackOrClass[0] : $callbackOrClass;
		$method = $method ?? (is_array($callbackOrClass) ? ($callbackOrClass[1] ?? null) : null);
		$method = $method ?? '__instanceConstruct';

		if ($class && $method && method_exists($class, $method)) {
			$callback = $this->prepareCallbackFunction($method, $path, $fullPath, $class, $args);
			return $this->resolveAndCall($callback, [], $call, $method);
		}

		return null;
	}

	/*
	 * =====================================================================
	 * UTILS
	 * =====================================================================
	 */

	/**
	 * Chuẩn hóa callback để trả về [class, method].
	 */
	protected function normalizeCallback($callback) {
		if ($callback instanceof \Closure) {
			return [null, $callback];
		}

		if (is_array($callback) && is_object($callback[0]) && is_string($callback[1])) {
			return [$callback[0], $callback[1]];
		}

		throw new \RuntimeException("Invalid callback format");
	}

	/**
	 * Build params for callable (route callback).
	 */
	protected function buildParametersForCallable($callback, $path, $fullPath, $requestPath, $args = [], $wpParams = []) {
		[$class, $method] = $this->normalizeCallback($callback);

		// Closure: normalizeCallback trả [null, Closure] → reflect chính Closure.
		if ($class === null) {
			return $this->getCallParams($path, $fullPath, $requestPath, $method, null, $args, $wpParams);
		}

		return $this->getCallParams($path, $fullPath, $requestPath, $class, $method, $args, $wpParams);
	}

	/*
	 * =====================================================================
	 * RIÊNG CỦA BẢN LITE (PHP thuần + WordPress core)
	 * =====================================================================
	 *
	 * Cùng tên, cùng vai trò, cùng thứ tự với section tương ứng của bản CORE.
	 */

	/**
	 * Response tạm mà $next trả về cho middleware.
	 *
	 * Nội dung mỗi lần một khác: middleware tự tính ETag từ nội dung này thì trình duyệt không nhầm là trang chưa thay đổi.
	 */
	protected function makeNextResponse() {
		return new \WP_HTTP_Response('OK ' . bin2hex(random_bytes(8)), 200);
	}

	/**
	 * Trình duyệt đã có đúng nội dung này (If-None-Match, If-Modified-Since) hay chưa.
	 *
	 * Bản LITE không có middleware "cache.headers" nên luôn trả đủ nội dung.
	 */
	protected function isNotModified(array $headers): bool {
		return false;
	}

	/**
	 * Request Precognition chỉ có ở bản CORE (middleware "precognitive" của Laravel). Luôn null = chạy action.
	 */
	protected function precognitionResponse(?RouteData $route, $callback, array $params) {
		return null;
	}

	/**
	 * Khởi tạo class với DI constructor.
	 * Container Lite có make() thì dùng, ngược lại manual DI (manualMakeClass()).
	 */
	protected function containerMake(string $class) {
		$app = $this->currentApp();

		return ($app && method_exists($app, 'make'))
			? $app->make($class)
			: $this->manualMakeClass($class);
	}

	/**
	 * Gọi callback với DI (theo tên param, type-hint, default value).
	 * Container Lite có call() thì dùng, ngược lại manual DI (manualResolveAndCall()).
	 */
	protected function callWithContainer($callback, array $params) {
		$app = $this->currentApp();

		return ($app && method_exists($app, 'call'))
			? $app->call($callback, $params)
			: $this->manualResolveAndCall($callback, $params);
	}

	/**
	 * Đồng bộ Lite Facade về container của plugin hiện tại.
	 *
	 * Lite không có Container::setInstance() / Model resolver toàn cục. Lite Facade
	 * lấy root qua $this->funcs->_getApplication() nên vốn đã tách theo plugin;
	 * bước này chỉ là lớp bảo vệ cho Facade dùng state static.
	 *
	 * Chỉ ghi khi khác, và xoá cache resolved instance khi đổi container
	 * (nếu Lite Facade có các method tương ứng).
	 */
	protected function bindContainerContext(): void {
		$container = $this->currentApp();

		if (!$container) {
			return;
		}

		$facade = \WPSPCORELITE\App\Support\Facades\Facade::class;

		if (!class_exists($facade) || !method_exists($facade, 'setFacadeApplication')) {
			return;
		}

		if (method_exists($facade, 'getFacadeApplication') && $facade::getFacadeApplication() === $container) {
			return;
		}

		if (method_exists($facade, 'clearResolvedInstances')) {
			$facade::clearResolvedInstances();
		}

		$facade::setFacadeApplication($container);
	}

	/**
	 * Nếu $className là Lite Request (kể cả class con) thì trả về request hiện tại; ngược lại null.
	 *
	 * - Type là class cha của request hiện tại → trả về chính instance đó.
	 * - Type là class con → createFrom() (nếu có) để chép dữ liệu sang, cache theo request + class.
	 *
	 * Cache dùng WeakMap theo request object: spl_object_id() được tái sử dụng sau khi
	 * request cũ bị giải phóng, nên request mới có thể nhận nhầm bản copy của request cũ.
	 */
	protected function resolveRequestForType(string $className) {
		if (!is_a($className, Request::class, true)) {
			return null;
		}

		$current = $this->resolveCurrentRequest();

		if (!$current) {
			return null;
		}

		if ($current instanceof $className) {
			return $current;
		}

		if (!method_exists($className, 'createFrom')) {
			return null;
		}

		static $copies = null;
		$copies ??= new \WeakMap();

		$perRequest = $copies[$current] ?? [];

		if (!isset($perRequest[$className])) {
			try {
				$perRequest[$className] = $className::createFrom($current);
			}
			catch (\Throwable $e) {
				return null;
			}
			$copies[$current] = $perRequest;
		}

		return $perRequest[$className];
	}

	/**
	 * Model binding cho model của Lite (OptionModel, UserModel): lấy ID từ tham số cùng tên rồi gọi $className::find().
	 *
	 * Không tìm thấy: param cho phép null → null, ngược lại → 404.
	 *
	 * @return array{0: bool, 1: mixed} [là model?, giá trị binding].
	 */
	protected function resolveModelParam(\ReflectionParameter $param, string $className, array $sources, bool $abort = true): array {
		if (!$this->isBindableModel($className)) {
			return [false, null];
		}

		unset($sources['attributes']);
		$id    = $this->routeInput($sources, $param->getName())[1];
		$model = is_scalar($id) && $id !== '' ? $className::find($id) : null;

		if (!$model && !$param->allowsNull()) {
			$this->failDataNotFound($abort);
		}

		return [true, $model];
	}

	/**
	 * Class mà resolveModelParam() tìm được từ dữ liệu của request.
	 */
	protected function isBindableModel(string $className): bool {
		return is_subclass_of($className, \WPSPCORELITE\App\Database\OptionModel::class) || is_a($className, \WPSPCORELITE\App\Database\UserModel::class, true);
	}

	/**
	 * Hỏi Gate của Lite (binding 'gate') cho 'can:' middleware, theo duck-typing:
	 * inspect() (có message) → allows().
	 *
	 * Không có Gate → TỪ CHỐI (an toàn hơn cho qua) và báo dev bằng _doing_it_wrong().
	 *
	 * @return array{0: bool, 1: ?string, 2: ?int} [được phép?, message, mã HTTP Policy yêu cầu]
	 */
	protected function authorizeAbility(string $ability, array $arguments, $request): array {
		$app  = $this->currentApp();
		$gate = null;

		try {
			if ($app && method_exists($app, 'bound') && method_exists($app, 'make') && $app->bound('gate')) {
				$gate = $app->make('gate');
			}

			if ($gate && method_exists($gate, 'inspect')) {
				$response = $gate->inspect($ability, $arguments);
				return [
					(bool)(method_exists($response, 'allowed') ? $response->allowed() : $response),
					method_exists($response, 'message') ? $response->message() : null,
					method_exists($response, 'status') ? $response->status() : null,
				];
			}

			if ($gate && method_exists($gate, 'allows')) {
				return [(bool)$gate->allows($ability, $arguments), null, null];
			}
		}
		catch (\Throwable $e) {
			return $this->handleAuthorizationError($e, $ability, $arguments);
		}

		if (function_exists('_doing_it_wrong')) {
			_doing_it_wrong('can:' . esc_html($ability), 'No Gate (binding "gate") is defined for permission checks. Route has been denied.', '');
		}

		return [false, null, null];
	}

	/**
	 * Exception mang mã HTTP và lý do từ chối của Policy.
	 */
	protected function makeDenialException(int $status, string $message): \Throwable {
		return (new AuthorizationException($message))->withStatus($status);
	}

	/**
	 * Trang lỗi (hoặc JSON) của exception đã chặn route, rồi dừng.
	 */
	protected function renderBlockingException(\Throwable $e): void {
		if ($e instanceof ValidationException) {
			$this->respondValidationFailure($e);
		}

		$status = $this->getResponseStatusCode($e);
		$title  = get_status_header_desc($status);

		// Mã WordPress không biết (vd: 419): không khai báo thì status_header() bỏ qua và trang lỗi mang mã 200.
		if ($title === '') {
			$title = $GLOBALS['wp_header_to_desc'][$status] = $status === 419 ? 'Page Expired' : 'Error';
		}

		$this->sendOwnErrorPage($e, $status);

		$this->abortWithStatus(
			$e->getMessage() ?: $title,
			$status,
			$status . ' - ' . $title,
			method_exists($e, 'getHeaders') ? (array)$e->getHeaders() : []
		);
	}

	/**
	 * Exception có method render() (giống Laravel), vd: các class trong App\Exceptions của plugin → gửi trang lỗi đó rồi dừng.
	 *
	 * render() tự in nội dung, hoặc trả về chuỗi, view, mảng (JSON), \WP_HTTP_Response.
	 */
	protected function sendOwnErrorPage(\Throwable $e, int $status): void {
		if ($this->runningInternalRestRequest || !method_exists($e, 'render') || !$this->canShowErrorPage()) {
			return;
		}

		// Mã lỗi mặc định, render() có thể gửi mã khác. Route REST đã đặt sẵn Content-Type JSON.
		if (!headers_sent()) {
			status_header($status);

			if (!$this->funcs->_wantsJson()) {
				header('Content-Type: text/html; charset=UTF-8');
			}
		}

		try {
			$result = $e->render($this->resolveCurrentRequest());
			$html   = $this->returnedHtml($result);
		}
		catch (\Throwable $renderException) {
			$this->reportException($renderException); // Trang lỗi riêng bị lỗi → dùng trang lỗi chung.
			return;
		}

		if (is_array($result)) {
			wp_send_json($result, $status);
		}

		if ($result instanceof \WP_HTTP_Response) {
			$this->sendHttpResponse($result);
		}

		echo $html;
		exit;
	}

	/**
	 * Cron và dòng lệnh không có trang nào để hiện: lỗi được ném lại và ghi log như bình thường.
	 */
	protected function canShowErrorPage(): bool {
		return PHP_SAPI !== 'cli' && !wp_doing_cron();
	}

	/**
	 * Chẩn đoán vì sao Gate từ chối (chỉ dùng khi WP_DEBUG): đối số và Gate có hay không.
	 */
	protected function describeAuthorizationContext(string $ability, array $arguments): string {
		$app     = $this->currentApp();
		$hasGate = $app && method_exists($app, 'bound') && $app->bound('gate');
		$args    = implode(', ', array_map([$this, 'describeAuthorizationArgument'], $arguments));

		if (!$hasGate) {
			return 'Arguments: [' . $args . '] | Gate: no binding "gate"';
		}

		$gate = $app->make('gate');

		// Gate của WPSPCORELITE (WPSPCORELITE\App\Auth\Access\Gate) tự mô tả sẽ dùng Policy / define / capability nào.
		if (method_exists($gate, 'explain')) {
			try {
				return 'Arguments: [' . $args . '] | ' . $gate->explain($ability, $arguments);
			}
			catch (\Throwable) {
			}
		}

		return 'Arguments: [' . $args . '] | Gate: ' . get_debug_type($gate);
	}

	/**
	 * Lite ThrottleRequests với RateLimiter của plugin.
	 * Báo cho dev khi dùng named limiter chưa khai báo.
	 */
	protected function makeThrottleMiddleware(array $parameters) {
		$limiter = $this->throttleRateLimiter($parameters);

		$this->warnUnknownNamedLimiter($limiter, $parameters);

		return new ThrottleRequests($limiter);
	}

	/**
	 * RateLimiter cho ThrottleRequests: binding 'rate.limiter' của Application (chứa named limiters
	 * khai báo trong AppServiceProvider). Không có binding → tạo từ cache của plugin.
	 * $parameters: tham số throttle (giữ cùng chữ ký với bản CORE, bản LITE không cần dùng).
	 */
	protected function throttleRateLimiter(array $parameters = []): \WPSPCORELITE\App\Cache\RateLimiter {
		$app = $this->currentApp();

		if ($app && method_exists($app, 'bound') && method_exists($app, 'make')) {
			if ($app->bound('rate.limiter')) {
				return $app->make('rate.limiter');
			}

			if ($app->bound('cache')) {
				$cache = $app->make('cache');
				return new \WPSPCORELITE\App\Cache\RateLimiter($cache->store($cache->getConfig('limiter') ?: null));
			}
		}

		// Không có container: cache của plugin theo mainPath (prefix = tên thư mục plugin).
		static $fallback = [];

		$mainPath = property_exists($this, 'mainPath') ? $this->mainPath : null;
		$key      = (string)$mainPath;

		if (!isset($fallback[$key])) {
			$cache          = new \WPSPCORELITE\App\Cache\Cache($mainPath);
			$fallback[$key] = new \WPSPCORELITE\App\Cache\RateLimiter($cache->store($cache->getConfig('limiter') ?: null));
		}

		return $fallback[$key];
	}

	/**
	 * Throttle vượt giới hạn / lỗi → dừng request.
	 *
	 * - ThrottleRequestsException → 429 (xem respondTooManyRequests()).
	 * - Lỗi khác → 500 (message chỉ hiện khi WP_DEBUG).
	 */
	protected function respondThrottleFailure(\Throwable $e): void {
		if ($e instanceof ThrottleRequestsException) {
			$this->respondTooManyRequests($e);
		}

		$this->reportException($e);
		$this->abortWithStatus($this->safeErrorMessage($e), 500, '500 - Internal Server Error');
	}

	/**
	 * Dữ liệu không hợp lệ → 422: JSON có 'errors' nếu client muốn JSON, ngược lại trang lỗi có nút quay lại.
	 */
	protected function respondValidationFailure(ValidationException $e): never {
		if ($this->runningInternalRestRequest) {
			throw $e;
		}

		if ($this->funcs->_wantsJson()) {
			wp_send_json($this->funcs->_response(false, null, $e->getMessage()) + ['errors' => $e->errors()], $e->status);
		}

		$items = array_map(fn($message) => '<li>' . esc_html($message) . '</li>', array_merge(...array_values($e->errors())));

		wp_die('<h1>' . $this->funcs->_trans('Invalid data', [], true) . '</h1><ul>' . implode('', $items) . '</ul>', $this->funcs->_trans('Invalid data', [], true), [
			'back_link' => true,
			'response'  => $e->status,
		]);
		exit;
	}

	/**
	 * Dừng request với status code: JSON nếu client muốn JSON, ngược lại wp_die().\
	 * Luôn dừng hẳn để không có output nào bị nối thêm sau response lỗi.
	 *
	 * $message là chữ thường (lý do của Policy, message của exception có thể chứa dữ liệu người dùng nhập):
	 * trang HTML escape tại đây, JSON giữ nguyên. Nơi gọi không tự escape.
	 */
	protected function abortWithStatus(string $message, int $status, string $title, array $headers = []): void {
		if ($this->runningInternalRestRequest) {
			throw $this->makeDenialException($status, $message);
		}

		if ($this->funcs->_wantsJson()) {
			$this->sendHeaders($headers);
			wp_send_json($this->funcs->_response(false, null, $message), $status);
			exit;
		}

		$this->sendHeaders($headers);

		// Action "index" của trang quản trị chạy khi wp-admin đã in khung trang: wp_die() chỉ in message vào khung, không gửi mã lỗi.
		if (!headers_sent()) {
			status_header($status);
		}

		wp_die('<h1>' . $title . '</h1><p>' . esc_html($message) . '</p>', $title, [
			'back_link' => true,
			'response'  => $status,
		]);

		exit;
	}

	/**
	 * Prefix dự phòng khi không có funcs (xem hookPrefix()).
	 */
	protected function defaultHookPrefix(): string {
		return 'wpsp_lite';
	}

	/**
	 * Gửi giá trị mà action trả về rồi dừng, giống bản CORE:
	 *
	 *   return Funcs::view('...');                return new \WP_HTTP_Response($data, 201, ['X-Header' => '...']);
	 *   return ['a' => 1];                        return 'Nội dung';
	 *
	 * Chuyển trang: wp_safe_redirect(...); exit;
	 * null, true, false, số nguyên (vd: return include ...; return printf(...);): action đã tự in nội dung
	 * → request chạy tiếp như bình thường.
	 */
	protected function sendReturnedResponse($result): void {
		if ($result === null || is_bool($result) || is_int($result)) {
			return;
		}

		// Controller dùng chung với REST API.
		if (is_wp_error($result)) {
			$result = rest_convert_error_to_response($result);
		}

		if (!$result instanceof \WP_HTTP_Response) {
			$result = new \WP_HTTP_Response($this->runAction(fn() => $this->returnedHtml($result)) ?? $result);
		}

		$this->mergeMiddlewareHeaders($result);
		$this->sendHttpResponse($result);
		exit;
	}

	/**
	 * Giá trị mà action của REST API trả về. Mảng, model, \WP_REST_Response, \WP_Error: WordPress tự xử lý.
	 * View → gửi HTML.
	 */
	protected function restResult($result) {
		if (!$result instanceof View) {
			return $this->mergeMiddlewareHeadersIntoData($result);
		}

		$html = $this->runAction(fn() => $result->render());
		$rest = new \WP_REST_Response(null, 200, ['Content-Type' => 'text/html; charset=' . get_option('blog_charset')]);

		$this->mergeMiddlewareHeaders($rest, $html);

		return $this->serveRestContent($rest, function() use ($html) {
			echo $html;
		});
	}

	/**
	 * $result có phải một Response hoàn chỉnh không.
	 */
	protected function isReturnedResponse($result): bool {
		return $result instanceof \WP_HTTP_Response;
	}

	/**
	 * HTML của view hoặc chuỗi mà action trả về, null = giá trị khác.
	 */
	protected function returnedHtml($result): ?string {
		return match (true) {
			is_string($result)       => $result,
			$result instanceof View  => $result->render(),
			default                  => null,
		};
	}

	/**
	 * Ghi log lỗi của route mà không dừng request.
	 */
	protected function reportException(\Throwable $e): void {
		$this->reportToLaravel($e);
		error_log('Uncaught ' . $e);
	}

	/**
	 * Báo lỗi cho Exception Handler của Laravel: log của plugin, reportable(), Telescope, Sentry...
	 *
	 * Bản LITE không có Laravel nên không báo đi đâu; giữ lại cho giống bản CORE.
	 */
	protected function reportToLaravel(\Throwable $e): void {
		// Plugin khác có thể đã chạy từ lúc action bắt đầu.
		$this->bindContainerContext();

		$this->pluginExceptionHandler()?->reportToLaravel($e);
	}

	protected function pluginExceptionHandler() {
		$handler = $this->funcs->_getRootNamespace() . '\\App\\Widen\\Exceptions\\Handler';

		return is_callable([$handler, 'instance']) ? $handler::instance() : null;
	}

	/**
	 * terminate() của middleware chỉ có ở bản CORE.
	 */
	protected function rememberTerminableMiddleware(object $middleware, $request): void {}

	/**
	 * Kiểm tra quyền và dữ liệu của FormRequest. Không đạt → gửi trang lỗi rồi dừng.
	 */
	protected function validateFormRequest($request): void {
		if (!$request instanceof FormRequest) {
			return;
		}

		try {
			$request->validateResolved();
		}
		catch (ValidationException $e) {
			$this->respondValidationFailure($e);
		}
		catch (AuthorizationException $e) {
			$this->abortWithStatus($e->getMessage(), 403, '403 - Forbidden');
		}
	}

	/**
	 * Bản LITE không có Router của Laravel nên không cần báo route hiện tại.
	 */
	protected function setRouterCurrentRoute(RouteData $route): void {}

	/**
	 * Action của request REST nội bộ: để exception tới Apis::runRestRequest(), không render rồi exit.
	 */
	protected function runInternalAction(\Closure $action) {
		try {
			return $action();
		}
		catch (\Throwable $e) {
			if (($this->getResponseStatusCode($e) ?? 500) >= 500) {
				$this->reportToLaravel($e);
			}

			throw $e;
		}
	}

	/**
	 * Gửi trang lỗi của exception mà action ném ra rồi dừng. Trở về bình thường = không có trang lỗi riêng, nơi gọi ném lại.
	 */
	protected function renderActionException(\Throwable $e): void {
		if ($e instanceof ValidationException) {
			$this->respondValidationFailure($e);
		}

		if (!$this->canShowErrorPage() || $this->getResponseStatusCode($e) === null) {
			return;
		}

		$this->dropMiddlewareCacheHeaders();
		$this->pluginExceptionHandler()?->report($e);
		$this->renderBlockingException($e);
	}

	/**
	 * Middleware ném exception: ghi nhớ làm lý do chặn route, hoặc ném lại nếu là lỗi thật.
	 *
	 * Không dừng request tại đây, vì middleware của nhiều route (menu, widget...) chạy trên mọi trang;
	 * trang lỗi chỉ gửi khi route được truy cập.
	 */
	protected function blockByException(\Throwable $e, $request): void {
		$status = $this->blockingExceptionStatus($e);

		if ($status === null) {
			$this->reportToLaravel($e);
			throw $e;
		}

		// Trang lỗi có thể không bao giờ được gửi → lỗi 5xx phải ghi log ngay.
		if ($status >= 500 && !method_exists($e, 'getStatusCode')) {
			$this->reportException($e);
		}

		$this->rememberBlockedMiddlewareResponse($request, $e);
	}

	/**
	 * Mã lỗi khi exception ném trong middleware nghĩa là "chặn route này", hoặc null nếu là lỗi thật (phải ném lại).
	 */
	protected function blockingExceptionStatus(\Throwable $e): ?int {
		return match (true) {
			$e instanceof ValidationException    => $e->status,
			$e instanceof AuthorizationException => $e->status() ?? 403,
			$e instanceof ModelNotFoundException => 404,
			method_exists($e, 'getStatusCode')   => (int)$e->getStatusCode(),
			isset($e->statusCode)                => (int)$e->statusCode,

			// Exception có trang lỗi riêng nhưng không khai báo mã, vd: QueryException của plugin.
			method_exists($e, 'render') && $this->canShowErrorPage() => 500,
			default                                                  => null,
		};
	}

	/**
	 * Middleware dạng class, viết theo kiểu WPSP hoặc kiểu Laravel:
	 *
	 * - EditorCapability::class / [EditorCapability::class, 'method']
	 * - [SanctumMiddleware::class, 'abilities:create:posts,edit:posts']
	 *       → middleware đọc ở $args['abilities'] = ['create:posts', 'edit:posts']
	 * - RoleMiddleware::class . ':editor,author' / RoleMiddleware::using('editor')
	 *       → handle($request, $next, 'editor', 'author')
	 * - 'auth:sanctum', 'signed', 'role:editor'
	 *       → tên ngắn có sẵn của Laravel, hoặc đăng ký bằng Route::aliasMiddleware() trong AppServiceProvider::boot()
	 *
	 * Viết sai (tên không tồn tại, thiếu method, middleware không nhận tham số) → chặn route và báo lỗi, không lặng lẽ
	 * bỏ phần viết sai: khi đó route trông như đã được bảo vệ nhưng thật ra không.
	 */
	protected function classMiddlewareLeaf(string $name, $method, array $args): array {
		$invalid = fn(string $message) => ['type' => 'invalid', 'message' => $message];

		[$class, $params] = array_pad(explode(':', ltrim($name, '\\'), 2), 2, null);

		if (!class_exists($class)) {
			$target = $this->middlewareAlias($class);

			if ($target === null) {
				return $invalid("Route middleware [$name] is not defined.");
			}

			if ($target instanceof \Closure) {
				return ['type' => 'closure', 'closure' => $target, 'args' => $args];
			}

			// Tên ngắn có thể trỏ tới 'Class:tham số'.
			[$class, $params] = array_pad(explode(':', $target . ($params === null ? '' : ':' . $params), 2), 2, null);

			if (!class_exists($class)) {
				return $invalid("Class [$class] of route middleware [$name] does not exist.");
			}
		}

		$params = ($params === null || $params === '') ? [] : explode(',', $params);

		// Phần tử thứ hai không phải method: 'tên:giá trị,giá trị' → $args['tên'].
		$argument = null;

		if (!is_string($method) || !method_exists($class, $method)) {
			if (!is_string($method) || !preg_match('/^([A-Za-z_]\w*):(.+)$/s', $method, $matches) || !method_exists($class, 'handle')) {
				return $invalid(sprintf('Middleware [%s] has no method [%s].', $class, is_string($method) ? $method : get_debug_type($method)));
			}

			$args[$matches[1]] = array_map('trim', explode(',', $matches[2]));

			$argument = $method;
			$method   = 'handle';
		}

		$takesArgs = $this->middlewareTakesArgs($class, $method);

		if ($argument !== null && !$takesArgs) {
			return $invalid("Middleware [$class] cannot receive [$argument]: $method() must declare an \$args parameter.");
		}

		if ($params && $takesArgs && !(new \ReflectionMethod($class, $method))->isVariadic()) {
			return $invalid("Middleware [$class] cannot receive [" . implode(',', $params) . "]: $method() must declare ...\$parameters after \$args.");
		}

		return ['type' => 'class', 'class' => $class, 'method' => $method, 'args' => $args, 'params' => $params];
	}

	/**
	 * Class (hoặc Closure) của một tên ngắn middleware, vd: 'auth', 'signed', 'role'. Không có → null.
	 *
	 * Bản LITE không có Router của Laravel nên không có tên ngắn nào.
	 */
	protected function middlewareAlias(string $name) {
		return null;
	}

	/**
	 * Middleware viết theo kiểu WPSP: có tham số $args (route, wpRestRequest, block hiện tại...).
	 */
	protected function middlewareTakesArgs($class, string $method): bool {
		foreach ((new \ReflectionMethod($class, $method))->getParameters() as $parameter) {
			if ($parameter->getName() === 'args' && !$parameter->isVariadic()) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Hai tham số đầu đặt tên khác $request, $next (vd: handle($req, Closure $n)) thì không truyền theo tên được.
	 */
	protected function middlewareIsPositional($class, string $method): bool {
		foreach (array_slice((new \ReflectionMethod($class, $method))->getParameters(), 0, 2) as $parameter) {
			if ($parameter->isOptional() || in_array($parameter->getName(), ['request', 'next'], true)) {
				continue;
			}

			$type = $parameter->getType();

			if (!$type instanceof \ReflectionNamedType || $type->isBuiltin() || $type->getName() === \Closure::class) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Gọi middleware dạng class.
	 *
	 * - Kiểu WPSP: handle($request, $next, $args = [], ...$parameters), DI theo tên tham số.
	 * - Kiểu Laravel: handle($request, $next, ...$parameters). Không truyền $args, vì mảng này sẽ rơi vào $parameters.
	 */
	protected function callMiddleware(array $callback, $request, \Closure $next, array $args, array $params) {
		$takesArgs = $this->middlewareTakesArgs(...$callback);

		if (!$takesArgs && ($params || $this->middlewareIsPositional(...$callback))) {
			return $callback($request, $next, ...$params);
		}

		$named = ['request' => $request, 'next' => $next] + ($takesArgs ? ['args' => $args] : []);

		return $this->callWithContainer($callback, array_merge($named, $params));
	}

	/**
	 * Middleware khai báo sai → ghi log và chặn route với mã 500. Message chỉ hiện khi bật debug.
	 *
	 * Không ném exception: middleware của nhiều route (menu, widget...) chạy trên mọi trang, một route viết sai sẽ làm hỏng cả website.
	 */
	protected function blockInvalidMiddleware(string $message, $request): bool {
		$e = new \InvalidArgumentException($message);

		$this->reportException($e);
		$this->rememberBlockedMiddlewareResponse($request, $this->makeDenialException(500, $this->funcs->_config('app.debug') ? $message : 'Internal Server Error.'));

		return false;
	}

	/*
	 * ---------------------------------------------------------------------
	 * Chỉ có ở bản LITE
	 * ---------------------------------------------------------------------
	 */

	/**
	 * 'throttle:30rpm' mà chưa khai báo RateLimiter::for('30rpm') → giống Laravel, ThrottleRequests hiểu
	 * thành (int)'30rpm' = 30 / phút. Báo cho dev biết (WP_DEBUG) thay vì im lặng.
	 */
	protected function warnUnknownNamedLimiter(\WPSPCORELITE\App\Cache\RateLimiter $limiter, array $parameters): void {
		$name = $parameters[0] ?? null;

		if ($name === null || is_numeric($name) || str_contains($name, '|') || $limiter->limiter($name) !== null) {
			return;
		}

		if (function_exists('_doing_it_wrong')) {
			_doing_it_wrong(
				'throttle:' . esc_html($name),
				sprintf('Rate limiter [%s] not yet declared. Call RateLimiter::for(\'%s\', ...) in AppServiceProvider::boot().', esc_html($name), esc_html($name)),
				''
			);
		}
	}

	/**
	 * Trả 429. Limit::response() có thể trả về:
	 * - \WP_HTTP_Response / \WP_REST_Response / object có get_status() → gửi đúng status, header, data.
	 * - chuỗi → dùng làm thông báo lỗi.
	 * - mảng → JSON.
	 * Không có response riêng → thông báo mặc định (JSON hoặc wp_die).
	 */
	protected function respondTooManyRequests(ThrottleRequestsException $e): void {
		$custom  = $e->getResponse();
		$headers = $e->getHeaders();

		if ($this->runningInternalRestRequest) {
			throw $this->makeDenialException(429, is_string($custom) && $custom !== '' ? $custom : $e->getMessage());
		}

		if (is_object($custom) && method_exists($custom, 'get_status')) {
			$this->sendHeaders(array_merge($headers, method_exists($custom, 'get_headers') ? (array)$custom->get_headers() : []));
			wp_send_json(method_exists($custom, 'get_data') ? $custom->get_data() : null, (int)$custom->get_status());
			exit;
		}

		if (is_array($custom)) {
			$this->sendHeaders($headers);
			wp_send_json($custom, 429);
			exit;
		}

		$message = is_string($custom) && $custom !== '' ? $custom : $e->getMessage();

		$this->abortWithStatus($message, 429, '429 - Too Many Requests', $headers);
	}

	/**
	 * Manual DI dựa trên Reflection (khi container không có call()).
	 *
	 * Thứ tự cho mỗi param: variadic (key số) → có sẵn trong $callParams
	 * → Request → instance cùng type trong $callParams → tự make class
	 * → default value → null.
	 */
	protected function manualResolveAndCall($callback, array $callParams = []) {
		if ($callback instanceof \Closure) {
			$reflection = new \ReflectionFunction($callback);
			$instance   = null;
		}
		elseif (is_array($callback)) {
			[$classOrInstance, $method] = $callback;

			$instance   = is_object($classOrInstance) ? $classOrInstance : $this->manualMakeClass($classOrInstance);
			$reflection = $this->reflectCallable($instance, $method);
		}
		else {
			throw new \InvalidArgumentException("Unsupported callback type for manual DI.");
		}

		$resolvedArgs = [];

		foreach ($reflection->getParameters() as $param) {
			// Variadic → nhận toàn bộ giá trị key số còn lại trong $callParams.
			if ($param->isVariadic()) {
				foreach (array_filter($callParams, 'is_int', ARRAY_FILTER_USE_KEY) as $value) {
					$resolvedArgs[] = $value;
				}
				break;
			}

			$paramName = $param->getName();
			$className = $this->getClassFromType($param->getType());

			// 1. Đã có sẵn trong $callParams
			if (array_key_exists($paramName, $callParams)) {
				$resolvedArgs[] = $callParams[$paramName];
				continue;
			}

			// 2. Class type-hint
			if ($className && class_exists($className)) {
				if ($requestInstance = $this->resolveRequestForType($className)) {
					$resolvedArgs[] = $requestInstance;
					continue;
				}

				foreach ($callParams as $argVal) {
					if ($argVal instanceof $className) {
						$resolvedArgs[] = $argVal;
						continue 2;
					}
				}

				$resolvedArgs[] = $this->manualMakeClass($className);
				continue;
			}

			// 3. Default value / 4. null
			$resolvedArgs[] = $param->isDefaultValueAvailable() ? $param->getDefaultValue() : null;
		}

		return $instance === null
			? $reflection->invokeArgs($resolvedArgs)
			: $reflection->invokeArgs($instance, $resolvedArgs);
	}

	/**
	 * Tự khởi tạo class và inject dependency vào constructor (đệ quy).
	 */
	protected function manualMakeClass(string $className) {
		if (!class_exists($className)) {
			throw new \RuntimeException("Class {$className} does not exist.");
		}

		$reflector = new \ReflectionClass($className);

		if (!$reflector->isInstantiable()) {
			throw new \RuntimeException("Class {$className} is not instantiable.");
		}

		$constructor = $reflector->getConstructor();

		if (is_null($constructor)) {
			return new $className();
		}

		$constructorParams = [];
		foreach ($constructor->getParameters() as $param) {
			$typeClass = $this->getClassFromType($param->getType());

			if ($typeClass && class_exists($typeClass)) {
				$constructorParams[] = $this->resolveRequestForType($typeClass) ?? $this->manualMakeClass($typeClass);
			}
			elseif ($param->isDefaultValueAvailable()) {
				$constructorParams[] = $param->getDefaultValue();
			}
			else {
				$constructorParams[] = null;
			}
		}

		return $reflector->newInstanceArgs($constructorParams);
	}

	/*
	 * ---------------------------------------------------------------------
	 * Tương thích ngược (bản LITE cũ). Plugin con có thể đang gọi các method này.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * @deprecated Dùng requestStash().
	 */
	protected function requestMemo($request, string $key, ?bool $value = null): ?bool {
		if (func_num_args() >= 3) {
			$this->requestStash($request, $key, $value);
			return $value;
		}

		$cached = $this->requestStash($request, $key);

		return $cached === null ? null : (bool)$cached;
	}

	/**
	 * @deprecated Dùng resolveClassParam().
	 */
	protected function resolveSpecialClassParam(string $name, string $className, $method) {
		if ($requestInstance = $this->resolveRequestForType($className)) {
			return $requestInstance;
		}

		if ($method === '__wpspConstruct' && class_exists($className)) {
			return $this->injectConstructProperty($name, $className);
		}

		return null;
	}

	/**
	 * @deprecated Dùng bindContainerContext().
	 */
	protected function syncContainerState($container): void {
		$this->bindContainerContext();
	}

}
