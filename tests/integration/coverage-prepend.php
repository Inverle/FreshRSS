<?php
declare(strict_types=1);

/**
 * `auto_prepend_file` of the PHP subprocesses (CLI scripts and Web servers) of the integration tests,
 * when `FRESHRSS_INTEGRATION_COVERAGE` is a directory: saves the code coverage of the process there (with pcov),
 * to be merged by `coverage-report.php`.
 */

$freshrssCoverageDir = getenv('FRESHRSS_INTEGRATION_COVERAGE');
if (is_string($freshrssCoverageDir) && is_dir($freshrssCoverageDir) && function_exists('pcov\start')) {
	\pcov\clear();
	\pcov\start();
	// Registered during the shutdown, so that it runs after the shutdown functions of FreshRSS
	register_shutdown_function(static function () use ($freshrssCoverageDir): void {
		register_shutdown_function(static function () use ($freshrssCoverageDir): void {
			\pcov\stop();
			$data = \pcov\collect(\pcov\all);
			file_put_contents($freshrssCoverageDir . '/' . uniqid(more_entropy: true) . '.json', json_encode($data));
		});
	});
}
