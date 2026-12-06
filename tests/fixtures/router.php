<?php
declare(strict_types=1);

/**
 * Router for PHP’s built-in Web server, serving the test fixtures over HTTP. See `README.md`.
 *
 * Usage: php -S 127.0.0.1:8000 tests/fixtures/router.php
 *
 * Environment variables:
 * - FRESHRSS_FIXTURES_ROOT: directory to serve instead of this one (e.g. a copy, to change files between two requests)
 * - FRESHRSS_FIXTURES_LOG: file to which one JSON line is appended per request
 */

if (PHP_SAPI !== 'cli-server') {
	die('This router is for PHP’s built-in Web server: php -S 127.0.0.1:8000 ' . __FILE__ . "\n");
}

const PLACEHOLDER_BASE_URL = 'http://fixtures.invalid';
const CONTENT_TYPES = [
	'atom' => 'application/atom+xml',
	'html' => 'text/html',
	'json' => 'application/json',
	'opml' => 'text/x-opml',
	'png' => 'image/png',
	'rss' => 'application/rss+xml',
	'txt' => 'text/plain',
	'xml' => 'application/xml',
];

function queryString(string $name): string {
	$value = $_GET[$name] ?? '';
	return is_string($value) ? $value : '';
}

/** @param array<string,mixed> $details */
function logRequest(int $status, array $details = []): void {
	$logFile = getenv('FRESHRSS_FIXTURES_LOG');
	if (is_string($logFile) && $logFile !== '') {
		$line = json_encode([
			'method' => $_SERVER['REQUEST_METHOD'] ?? '',
			'uri' => $_SERVER['REQUEST_URI'] ?? '',
			'status' => $status,
			'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
		] + $details, JSON_UNESCAPED_SLASHES);
		file_put_contents($logFile, $line . "\n", FILE_APPEND | LOCK_EX);
	}
}

function respond(int $status, string $body = '', string $contentType = 'text/plain; charset=UTF-8'): never {
	http_response_code($status);
	if ($status !== 304 && $status !== 204) {
		header('Content-Type: ' . $contentType);
		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') {
			echo $body;
		}
	}
	logRequest($status);
	exit();
}

/** A deterministic RSS feed of `items` items (max 10000) with `size` bytes of content each (max 16 MiB) */
function generatedRss(string $baseUrl, int $items, int $size): string {
	$xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" .
		'<rss version="2.0"><channel><title>Generated feed</title><link>' . $baseUrl . '/pages/</link>' .
		'<description>' . $items . ' items of ' . $size . ' bytes</description>' . "\n";
	for ($i = $items; $i >= 1; $i--) {
		$xml .= '<item><guid isPermaLink="false">generated-' . $i . '</guid><title>Generated item ' . $i . '</title>' .
			'<link>' . $baseUrl . '/pages/article-1.html?item=' . $i . '</link>' .
			'<pubDate>' . gmdate(DATE_RSS, 1704067200 + $i * 3600) . '</pubDate>' .
			'<description><![CDATA[<p>' . str_pad('', max(0, $size - 7), 'Lorem ipsum dolor sit amet. ') . '</p>]]></description></item>' . "\n";
	}
	return $xml . '</channel></rss>' . "\n";
}

$root = getenv('FRESHRSS_FIXTURES_ROOT');
$root = realpath(is_string($root) && $root !== '' ? $root : __DIR__);
if ($root === false) {
	respond(500, 'Invalid FRESHRSS_FIXTURES_ROOT');
}
$requestUri = is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/';
$path = rawurldecode(parse_url($requestUri, PHP_URL_PATH) ?: '/');
$host = is_string($_SERVER['HTTP_HOST'] ?? null) ? $_SERVER['HTTP_HOST'] : '127.0.0.1';
$baseUrl = 'http://' . $host;

if (($delay = (float)queryString('delay')) > 0) {
	usleep((int)(min($delay, 30) * 1_000_000));
}

foreach ((array)($_GET['header'] ?? []) as $header) {
	if (is_string($header) && str_contains($header, ':')) {
		header($header, false);
	}
}

if (($auth = queryString('auth')) !== '') {
	[$user, $password] = explode(':', $auth, 2) + ['', ''];
	if (($_SERVER['PHP_AUTH_USER'] ?? null) !== $user || ($_SERVER['PHP_AUTH_PW'] ?? null) !== $password) {
		header('WWW-Authenticate: Basic realm="FreshRSS fixtures"');
		respond(401, 'Unauthorized');
	}
}

$status = (int)queryString('status');
if (($redirect = queryString('redirect')) !== '') {
	header('Location: ' . $redirect);
	respond($status >= 300 && $status < 400 ? $status : 301);
}

if ($path === '/generated/rss.xml') {
	$body = generatedRss($baseUrl, min(max((int)(queryString('items') ?: 10), 0), 10_000), min(max((int)(queryString('size') ?: 100), 0), 16 << 20));
	$extension = 'rss';
	$modified = 1704067200;
} else {
	$file = realpath($root . $path);
	$extension = $file === false ? '' : strtolower(pathinfo($file, PATHINFO_EXTENSION));
	if ($file === false || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !is_file($file) || !isset(CONTENT_TYPES[$extension])) {
		respond($status >= 400 ? $status : 404, 'Not found');
	}
	$body = file_get_contents($file);
	if ($body === false) {
		respond(500, 'Cannot read file');
	}
	$body = $extension === 'png' ? $body : str_replace(PLACEHOLDER_BASE_URL, $baseUrl, $body);
	$modified = filemtime($file) ?: time();
}

$contentType = queryString('type') ?: CONTENT_TYPES[$extension];
if ($status >= 400) {
	respond($status, $body, $contentType);
}

if (queryString('validators') !== '0') {
	$etag = '"' . sha1($body) . '"';
	header('ETag: ' . $etag);
	header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $modified) . ' GMT');
	$ifNoneMatch = $_SERVER['HTTP_IF_NONE_MATCH'] ?? null;
	$ifModifiedSince = is_string($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? null) ? strtotime($_SERVER['HTTP_IF_MODIFIED_SINCE']) : false;
	if (is_string($ifNoneMatch) ? in_array($etag, array_map('trim', explode(',', $ifNoneMatch)), true) :
		($ifModifiedSince !== false && $ifModifiedSince >= $modified)) {
		respond(304);
	}
}

respond($status >= 200 ? $status : 200, $body, $contentType);
