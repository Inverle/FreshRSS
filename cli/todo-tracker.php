#!/usr/bin/env php
<?php
declare(strict_types=1);
require_once __DIR__ . '/_cli.php';
require_once __DIR__ . '/TodoTracker.php';

$cliOptions = new class extends CliOptionsParser {
	public string $bodyFile;
	public string $output;
	public string $archiveFile;
	public string $summaryFile;
	public string $repo;
	public string $rev;
	public string $since;
	public bool $dryRun;
	public bool $help;

	public function __construct() {
		$this->addRequiredOption('bodyFile', (new CliOption('body-file', 'b')));
		$this->addOption('output', (new CliOption('output', 'o')));
		$this->addOption('archiveFile', (new CliOption('archive-file')));
		$this->addOption('summaryFile', (new CliOption('summary-file')));
		$this->addOption('repo', (new CliOption('repo')), getenv('GITHUB_REPOSITORY') ?: 'FreshRSS/FreshRSS');
		$this->addOption('rev', (new CliOption('rev')), 'HEAD');
		$this->addOption('since', (new CliOption('since')));
		$this->addOption('dryRun', (new CliOption('dry-run'))->withValueNone());
		$this->addOption('help', (new CliOption('help', 'h'))->withValueNone());
		parent::__construct();
	}
};

if ($cliOptions->help) {
	echo <<<'HELP'
	Update the list of the TODO and FIXME comments of the source code in the body of a GitHub issue,
	with the ones removed from the code since the list was started (run by `.github/workflows/todo-tracker.yml`).

	Usage: cli/todo-tracker.php --body-file FILE [ --output FILE --archive-file FILE --summary-file FILE --repo OWNER/NAME --rev COMMIT --since COMMIT --dry-run ]
	-b, --body-file   current body of the issue, e.g. from `gh issue view 7923 --json body --jq .body`
	-o, --output      file to write the new body to, only if it changed
	--archive-file    file to write the oldest completed items to, when they don't fit in the body anymore (to post as a comment)
	--summary-file    file to append a Markdown summary to, e.g. `$GITHUB_STEP_SUMMARY`
	--repo            repository of the links (default: `$GITHUB_REPOSITORY`, or FreshRSS/FreshRSS)
	--rev             commit to list the comments of (default: HEAD)
	--since           commit to compare with when the body doesn't have a list yet (default: none, nothing is completed)
	--dry-run         print the new body and its diff with the current one

	HELP;
	exit(0);
}
if (!empty($cliOptions->errors)) {
	fail('FreshRSS error: ' . array_shift($cliOptions->errors) . "\n" . $cliOptions->usage);
}

$body = file_get_contents($cliOptions->bodyFile);
if ($body === false) {
	fail('FreshRSS error: cannot read ' . $cliOptions->bodyFile);
}
$tracker = new TodoTracker($cliOptions->repo, dirname(__DIR__));
try {
	$result = $tracker->update($body, $cliOptions->rev, $cliOptions->since ?? null);
} catch (RuntimeException $e) {
	fail('FreshRSS error: ' . $e->getMessage());
}

if (isset($cliOptions->summaryFile)) {
	file_put_contents($cliOptions->summaryFile, "### Tracking of the TODO comments\n\n" . $result['summary'] . "\n", FILE_APPEND);
}
if ($result['changed'] && isset($cliOptions->output)) {
	file_put_contents($cliOptions->output, $result['body']);
}
if ($result['archive'] !== [] && isset($cliOptions->archiveFile)) {
	file_put_contents($cliOptions->archiveFile, "Completed items moved out of the issue body, because of its size limit:\n\n" .
		implode("\n", $result['archive']) . "\n");
}

if ($cliOptions->dryRun) {
	echo $result['body'], "\n\n";
	if ($result['archive'] !== []) {
		echo "Moved to a comment:\n", implode("\n", $result['archive']), "\n\n";
	}
	$old = tempnam(sys_get_temp_dir(), 'todo-tracker');
	$new = tempnam(sys_get_temp_dir(), 'todo-tracker');
	if ($old !== false && $new !== false) {
		file_put_contents($old, rtrim(str_replace("\r\n", "\n", $body)) . "\n");
		file_put_contents($new, rtrim($result['body']) . "\n");
		passthru('git diff --no-index --no-ext-diff -- ' . escapeshellarg($old) . ' ' . escapeshellarg($new));
		unlink($old);
		unlink($new);
	}
	echo "\n";
}
echo $result['summary'];
