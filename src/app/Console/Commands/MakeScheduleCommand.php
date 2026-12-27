<?php

namespace WPSPCORELITE\App\Console\Commands;

use WPSPCORELITE\App\Console\Command;
use WPSPCORELITE\App\Support\Facades\File;
use WPSPCORELITE\App\Console\Traits\CommandsTrait;

class MakeScheduleCommand extends Command {

	use CommandsTrait;

	protected $signature = 'make:schedule
        {hook? : The hook name of the schedule.}
        {--type= : The type of the schedule (only "wordpress" is supported in WPSP Lite).}
        {interval? : The interval of the schedule.}';

	protected $description = 'Create a new schedule. | Eg: php artisan make:schedule custom_schedule_hook --type=wordpress hourly';

	protected $help = 'This command allows you to create a schedule.';

	public function handle() {
		/**
		 * ---
		 * Funcs.
		 * ---
		 */
		$this->funcs = $this->getLaravel()->make("funcs");
		$mainPath    = $this->funcs->mainPath;

		/**
		 * ---
		 * Khai báo, hỏi và kiểm tra.
		 * ---
		 */
		$hook = $this->argument('hook');

		// Nếu không khai báo, hãy hỏi.
		if (!$hook) {
			$hook = $this->ask('Please enter the hook of the schedule (Eg: custom_schedule_hook)');

			// Nếu không có câu trả lời, hãy thoát.
			if (empty($hook)) {
				$this->error('Missing hook for the schedule. Please try again.');
				return 1;
			}

			// Nếu có câu trả lời, hãy tiếp tục hỏi.
			$interval = $this->ask('Please enter the interval of the schedule (everyMinute, hourly, daily, weekly, monthly, yearly,...)', 'everyMinute');
		}

		// Chuẩn bị thêm các biến để sử dụng.
		$className = preg_replace('/[^A-Za-z0-9_]/', '_', $hook);
		$type      = $this->option('type') ?: 'wordpress';
		$interval  = $interval ?? $this->argument('interval') ?: 'everyMinute';

		// WPSP Lite không có Schedule của Laravel nên chỉ hỗ trợ lịch của WordPress.
		if ($type !== 'wordpress') {
			$this->error('Schedule type: "' . $type . '" is not supported in WPSP Lite. Please use "wordpress".');
			return 1;
		}

		// Lịch của WordPress cần tên chu kỳ đã đăng ký trong routes/Schedules.php.
		$interval = $this->wordpressInterval($interval);

		// Kiểm tra chuỗi hợp lệ.
		$this->validateSlug($hook, 'hook');
		if ($type === 'wpsp') {
			$this->validateClassName($interval, 'interval'); // Dùng làm tên hàm: ->everyMinute()
		}
		else {
			$this->validateSlug($interval, 'interval', false); // Chỉ là chuỗi tên chu kỳ của WordPress, vd: "5min".
		}

		// Kiểm tra tồn tại.
		$classPath = $mainPath . '/app/WordPress/Schedules/' . $className . '.php';

		if (File::exists($classPath)) {
			$this->error('Schedule: "' . $hook . '" already exists! Please try again.');
			return 1;
		}

		/**
		 * ---
		 * Class.
		 * ---
		 */
		$stub = File::get(__DIR__ . '/../Stubs/Schedules/schedule.stub');
		$stub = str_replace(
			['{{ class_name }}', '{{ hook }}', '{{ interval }}', '{{ type }}'],
			[$className, $hook, $interval, $type],
			$stub
		);
		$stub = $this->replaceNamespaces($stub);

		File::ensureDirectoryExists(dirname($classPath));
		File::put($classPath, $stub);

		/**
		 * ---
		 * Function.
		 * ---
		 */
		$func = File::get(__DIR__ . '/../Funcs/Schedules/schedule.func');
		$func = str_replace(
			['{{ class_name }}', '{{ hook }}', '{{ interval }}', '{{ type }}'],
			[$className, $hook, $interval, $type],
			$func
		);

		/**
		 * ---
		 * Use.
		 * ---
		 */
		$use = File::get(__DIR__ . '/../Uses/Schedules/schedule.use');
		$use = str_replace(
			['{{ class_name }}', '{{ hook }}', '{{ interval }}', '{{ type }}'],
			[$className, $hook, $interval, $type],
			$use
		);
		$use = $this->replaceNamespaces($use);

		/**
		 * ---
		 * Thêm class vào route.
		 * ---
		 */
		$this->addClassToRoute('Schedules', 'schedules', $func, $use);

		// Done.
		$this->info('Created new schedule: "' . $hook . '"');

		return 0;
	}

}
