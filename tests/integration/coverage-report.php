<?php
declare(strict_types=1);

/**
 * Merge the code coverage saved by `coverage-prepend.php` (CLI scripts and Web servers of the integration tests),
 * optionally with the coverage of the unit tests (`phpunit --coverage-php`), and print the line coverage per area.
 * Requires pcov. See `docs/en/developers/03_Running_tests.md`.
 *
 * Usage: php tests/integration/coverage-report.php <directory of FRESHRSS_INTEGRATION_COVERAGE> [unit-tests.cov] [--html=<directory>]
 */

use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData;
use SebastianBergmann\CodeCoverage\Driver\Selector;
use SebastianBergmann\CodeCoverage\Filter;
use SebastianBergmann\CodeCoverage\Node\File;
use SebastianBergmann\CodeCoverage\Report\Html\Facade as HtmlReport;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

const AREAS = ['app/*.php', 'app/Controllers', 'app/Models', 'app/Services', 'app/Utils', 'app/views', 'lib/Minz', 'lib/*.php', 'cli', 'p'];

$root = dirname(__DIR__, 2);
$arguments = array_slice(array_values(array_filter(is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [], 'is_string')), 1);
$html = '';
foreach ($arguments as $i => $argument) {
	if (str_starts_with($argument, '--html=')) {
		$html = substr($argument, 7);
		unset($arguments[$i]);
	}
}
[$integrationDir, $unitFile] = array_values($arguments) + ['', ''];
if (!is_dir($integrationDir)) {
	fwrite(STDERR, "Usage: php tests/integration/coverage-report.php <coverage directory> [unit-tests.cov] [--html=<directory>]\n");
	exit(1);
}

/** The area of a file of FreshRSS, or null if outside of the measured code */
function area(string $relativePath): ?string {
	foreach (['app', 'lib'] as $directory) {
		if (str_starts_with($relativePath, $directory . '/') && substr_count($relativePath, '/') === 1) {
			return $directory . '/*.php';
		}
	}
	foreach (AREAS as $area) {
		if (str_starts_with($relativePath, $area . '/')) {
			return $area;
		}
	}
	return null;
}

$filter = new Filter();
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
	/** @var SplFileInfo $file */
	$path = $file->getPathname();
	if (in_array($file->getExtension(), ['php', 'phtml'], true) && area(substr($path, strlen($root) + 1)) !== null) {
		$filter->includeFile($path);
	}
}

$coverage = new CodeCoverage((new Selector())->forLineCoverage($filter), $filter);
foreach (glob($integrationDir . '/*.json') ?: [] as $i => $jsonFile) {
	$data = json_decode(file_get_contents($jsonFile) ?: '', true);
	if (is_array($data)) {
		/** @var array<string,array<int,int>> $data */
		$coverage->append(RawCodeCoverageData::fromXdebugWithoutPathCoverage($data), 'integration-' . $i);
	}
}
if ($unitFile !== '') {
	$unitCoverage = include $unitFile;
	if (!($unitCoverage instanceof CodeCoverage)) {
		fwrite(STDERR, "Invalid coverage file: {$unitFile}\n");
		exit(1);
	}
	$coverage->merge($unitCoverage);
}

$executable = array_fill_keys(AREAS, 0);
$executed = array_fill_keys(AREAS, 0);
foreach ($coverage->getReport() as $node) {
	if ($node instanceof File) {
		$area = area(substr($node->pathAsString(), strlen($root) + 1));
		if ($area !== null) {
			$executable[$area] += $node->numberOfExecutableLines();
			$executed[$area] += $node->numberOfExecutedLines();
		}
	}
}
$executable['Total'] = array_sum($executable);
$executed['Total'] = array_sum($executed);
echo "| Area | Lines covered | Line coverage |\n| --- | ---: | ---: |\n";
foreach ($executable as $area => $lines) {
	printf("| `%s` | %d / %d | %.1f %% |\n", $area, $executed[$area], $lines, $lines > 0 ? 100 * $executed[$area] / $lines : 0);
}

if ($html !== '') {
	(new HtmlReport())->process($coverage, $html);
}
