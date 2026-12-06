<?php
declare(strict_types=1);

/**
 * Base class of the integration tests: each test class gets its own FreshRSS installation,
 * in a temporary data directory (`DATA_PATH`), with the database chosen by `FRESHRSS_INTEGRATION_DB`.
 * The CLI scripts are run as subprocesses, the fixtures of `tests/fixtures/` are served by PHP’s built-in Web server,
 * and so is FreshRSS itself (`p/`) when a test class needs it (`$webServer = true`).
 * See `docs/en/developers/03_Running_tests.md`.
 */
abstract class IntegrationTestCase extends \PHPUnit\Framework\TestCase {
	/** Whether to serve FreshRSS (`p/`) over HTTP */
	protected static bool $webServer = false;
	/**
	 * Options of `cli/do-install.php` added to the default ones
	 * @var array<string,string|bool>
	 */
	protected static array $installOptions = [];

	protected static string $tmpPath = '';
	protected static string $dataPath = '';
	/** Copy of `tests/fixtures/`, served by `$fixturesUrl`, which a test may change */
	protected static string $fixturesPath = '';
	protected static string $fixturesUrl = '';
	protected static string $freshrssUrl = '';
	protected static string $dbType = 'sqlite';
	protected static string $dbPrefix = '';
	/** @var list<resource> */
	private static array $servers = [];

	#[\Override]
	public static function setUpBeforeClass(): void {
		self::$dbType = getenv('FRESHRSS_INTEGRATION_DB') ?: 'sqlite';
		if (!in_array(self::$dbType, ['sqlite', 'pgsql', 'mysql'], true)) {
			throw new RuntimeException('FRESHRSS_INTEGRATION_DB must be one of: sqlite, pgsql, mysql');
		}
		self::$tmpPath = sys_get_temp_dir() . '/freshrss-it-' . bin2hex(random_bytes(4));
		self::$dataPath = self::$tmpPath . '/data';
		self::$fixturesPath = self::$tmpPath . '/fixtures';
		self::$dbPrefix = 'it' . bin2hex(random_bytes(3)) . '_';
		self::copyDirectory(TESTS_PATH . '/fixtures', self::$fixturesPath);
		mkdir(self::$dataPath, 0770, true);
		mkdir(self::$tmpPath . '/sessions');

		self::$fixturesUrl = self::startServer(['-t', self::$fixturesPath, TESTS_PATH . '/fixtures/router.php'],
			['FRESHRSS_FIXTURES_ROOT' => self::$fixturesPath, 'FRESHRSS_FIXTURES_LOG' => self::$tmpPath . '/fixtures.log']);
		$baseUrl = '';
		if (static::$webServer) {
			self::$freshrssUrl = self::startServer(['-t', PUBLIC_PATH], ['PHP_CLI_SERVER_WORKERS' => '4']);
			$baseUrl = self::$freshrssUrl;
		}

		file_put_contents(self::$dataPath . '/config.custom.php', '<?php return ' . var_export([
			// Like an administrator allowing a feed server on the local network
			'internal_host_allowlist' => [parse_url(self::$fixturesUrl, PHP_URL_HOST) . ':' . parse_url(self::$fixturesUrl, PHP_URL_PORT)],
			// As if the HTTP cache of the feeds had expired (after 800 s by default), so that a refresh sends a (conditional) request
			'limits' => ['cache_duration' => 0, 'cache_duration_min' => 0],
		], true) . ";\n");

		self::cliOk('prepare.php');
		$options = ['default-user' => 'admin', 'environment' => 'development', 'base-url' => $baseUrl, 'db-type' => self::$dbType];
		if (self::$dbType !== 'sqlite') {
			$options += [
				'db-host' => getenv('FRESHRSS_INTEGRATION_DB_HOST') ?: '127.0.0.1',
				'db-user' => getenv('FRESHRSS_INTEGRATION_DB_USER') ?: 'freshrss',
				'db-password' => getenv('FRESHRSS_INTEGRATION_DB_PASSWORD') ?: 'freshrss',
				'db-base' => getenv('FRESHRSS_INTEGRATION_DB_BASE') ?: 'freshrss',
				'db-prefix' => self::$dbPrefix,
			];
		}
		self::cliOk('do-install.php', array_merge($options, static::$installOptions));
		self::cliOk('create-user.php', ['user' => 'admin', 'password' => 'admin-password', 'no-default-feeds' => true]);
	}

	#[\Override]
	public static function tearDownAfterClass(): void {
		if (self::$dbType !== 'sqlite' && self::$dataPath !== '') {
			// Drop the tables of the users
			foreach (explode("\n", trim(self::cli('list-users.php')['stdout'])) as $user) {
				if ($user !== '') {
					self::cli('delete-user.php', ['user' => $user]);
				}
			}
		}
		foreach (self::$servers as $server) {
			proc_terminate($server);
			proc_close($server);
		}
		self::$servers = [];
		if (!in_array(getenv('FRESHRSS_INTEGRATION_KEEP'), [false, '', '0'], true)) {
			fwrite(STDERR, 'Kept: ' . self::$tmpPath . "\n");
		} elseif (self::$tmpPath !== '' && is_dir(self::$tmpPath)) {
			self::removeDirectory(self::$tmpPath);
		}
	}

	/**
	 * Command to run PHP in a subprocess, with code coverage when `FRESHRSS_INTEGRATION_COVERAGE` is a directory
	 * @return list<string>
	 */
	private static function php(): array {
		$command = [PHP_BINARY];
		if (is_dir(getenv('FRESHRSS_INTEGRATION_COVERAGE') ?: '') && extension_loaded('pcov')) {
			array_push($command, '-d', 'pcov.enabled=1', '-d', 'pcov.directory=' . FRESHRSS_PATH,
				'-d', 'pcov.exclude=~/(vendor|tests|lib/(simplepie|phpmailer|marienfressinaud|phpgt))/~',
				'-d', 'auto_prepend_file=' . __DIR__ . '/coverage-prepend.php');
		}
		return $command;
	}

	/** @return array<string,string> */
	private static function environment(): array {
		$env = getenv();
		unset($env['FRESHRSS_ENV']);	// Set to `silent` by phpunit.xml for the unit tests
		$env['DATA_PATH'] = self::$dataPath;
		$env['TZ'] = 'UTC';
		return $env;
	}

	/**
	 * Start PHP’s built-in Web server on a free port.
	 * @param list<string> $arguments
	 * @param array<string,string> $env
	 * @return string The base URL of the server, e.g. `http://127.0.0.1:12345`
	 */
	private static function startServer(array $arguments, array $env = []): string {
		$log = self::$tmpPath . '/server-' . count(self::$servers) . '.log';
		$command = array_merge(self::php(), ['-d', 'session.save_path=' . self::$tmpPath . '/sessions', '-S', '127.0.0.1:0'], $arguments);
		$process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
			$pipes, FRESHRSS_PATH, $env + self::environment());
		if ($process === false) {
			throw new RuntimeException('Cannot start PHP’s built-in Web server');
		}
		self::$servers[] = $process;
		for ($i = 0; $i < 100; $i++) {	// 10 seconds
			if (preg_match('#\((http://127\.0\.0\.1:\d+)\) started#', (string)@file_get_contents($log), $matches) === 1) {
				return $matches[1];
			}
			usleep(100_000);
		}
		throw new RuntimeException('PHP’s built-in Web server did not start: ' . @file_get_contents($log));
	}

	/**
	 * Run a CLI script of FreshRSS.
	 * @param array<string|int,string|int|bool|list<string>> $options `--name value`, `true` for an option without value,
	 *  a list for a repeated option, or an integer key for a raw argument
	 * @return array{exit:int,stdout:string,stderr:string}
	 */
	protected static function cli(string $script, array $options = [], ?string $stdin = null): array {
		$command = array_merge(self::php(), [FRESHRSS_PATH . '/cli/' . $script]);
		foreach ($options as $name => $values) {
			if (is_int($name)) {
				$command[] = is_scalar($values) ? (string)$values : '';
				continue;
			}
			foreach (is_array($values) ? $values : [$values] as $value) {
				if ($value === false) {
					continue;
				}
				$command[] = '--' . $name;
				if ($value !== true) {
					$command[] = (string)$value;
				}
			}
		}
		$process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, FRESHRSS_PATH, self::environment());
		if ($process === false) {
			throw new RuntimeException('Cannot run ' . $script);
		}
		fwrite($pipes[0], $stdin ?? '');
		fclose($pipes[0]);
		$stdout = stream_get_contents($pipes[1]) ?: '';
		$stderr = stream_get_contents($pipes[2]) ?: '';
		fclose($pipes[1]);
		fclose($pipes[2]);
		return ['exit' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
	}

	/**
	 * Run a CLI script of FreshRSS, which must succeed without PHP error.
	 * @param array<string|int,string|int|bool|list<string>> $options
	 * @return string The standard output
	 */
	protected static function cliOk(string $script, array $options = [], ?string $stdin = null): string {
		$result = self::cli($script, $options, $stdin);
		self::assertSame(0, $result['exit'], $script . ' failed: ' . $result['stderr'] . $result['stdout']);
		self::assertNoPhpError($result['stderr'] . $result['stdout'], $script);
		return $result['stdout'];
	}

	protected static function assertNoPhpError(string $output, string $message = ''): void {
		self::assertDoesNotMatchRegularExpression('/\b(PHP )?(Fatal error|Warning|Notice|Deprecated|Parse error):/', $output, $message);
	}

	/** Get a fixture as served over HTTP (i.e. with its URLs pointing to the fixture server), saved in a temporary file */
	protected static function fixtureFile(string $path): string {
		$response = (new IntegrationHttpClient())->request('GET', self::$fixturesUrl . '/' . $path);
		self::assertSame(200, $response['status'], $path);
		$file = self::$tmpPath . '/' . basename($path);
		file_put_contents($file, $response['body']);
		return $file;
	}

	/**
	 * Skip the rest of a test because of a known bug, as long as the bug is there: the test runs again normally once fixed.
	 * @phpstan-assert false $bugIsThere
	 */
	protected static function skipIfKnownBug(bool $bugIsThere, string $description): void {
		if ($bugIsThere) {
			self::markTestSkipped('Known bug: ' . $description);
		}
	}

	/** Replace a served fixture by another one of `tests/fixtures/`, e.g. a newer version of a feed, or the original one */
	protected static function replaceFixture(string $path, string $byPath): void {
		copy(TESTS_PATH . '/fixtures/' . $byPath, self::$fixturesPath . '/' . $path);
		touch(self::$fixturesPath . '/' . $path, time() + 1);	// New Last-Modified
	}

	/** @return list<array<string,mixed>> The requests received by the fixture server */
	protected static function fixtureRequests(): array {
		$requests = [];
		foreach (file(self::$tmpPath . '/fixtures.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
			$request = json_decode($line, true);
			if (is_array($request) && is_array_keys_string($request)) {
				$requests[] = $request;
			}
		}
		return $requests;
	}

	/** Connection to the database of FreshRSS, to check what is stored */
	protected static function pdo(string $user): PDO {
		$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
		$host = getenv('FRESHRSS_INTEGRATION_DB_HOST') ?: '127.0.0.1';
		$base = getenv('FRESHRSS_INTEGRATION_DB_BASE') ?: 'freshrss';
		$dbUser = getenv('FRESHRSS_INTEGRATION_DB_USER') ?: 'freshrss';
		$password = getenv('FRESHRSS_INTEGRATION_DB_PASSWORD') ?: 'freshrss';
		return match (self::$dbType) {
			'pgsql' => new PDO("pgsql:host={$host};dbname={$base}", $dbUser, $password, $options),
			'mysql' => new PDO("mysql:host={$host};dbname={$base};charset=utf8mb4", $dbUser, $password, $options),
			default => new PDO('sqlite:' . self::$dataPath . '/users/' . $user . '/db.sqlite', null, null, $options),
		};
	}

	/** Name of a table of a user, e.g. `entry` */
	protected static function table(string $user, string $table): string {
		return self::$dbType === 'sqlite' ? $table : self::$dbPrefix . $user . '_' . $table;
	}

	/**
	 * Run a query on the tables of a user, written with `{entry}` for the table `entry` of that user,
	 * and backticks around case-sensitive column names such as `lastSeen`
	 * @param array<int|string,int|string> $params
	 * @return list<array<string,mixed>>
	 */
	protected static function query(string $user, string $sql, array $params = []): array {
		$sql = preg_replace_callback('/\{(\w+)\}/', fn(array $m): string => self::table($user, $m[1]), $sql) ?? '';
		if (self::$dbType === 'pgsql') {
			$sql = str_replace('`', '"', $sql);
		}
		$statement = self::pdo($user)->prepare($sql);
		if ($statement === false || !$statement->execute($params)) {
			throw new RuntimeException('SQL error: ' . $sql);
		}
		$rows = [];
		foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
			if (is_array($row)) {
				// Binary columns of PostgreSQL, such as `hash`, are streams
				$rows[] = array_map(static fn(mixed $value): mixed => is_resource($value) ? stream_get_contents($value) : $value, $row);
			}
		}
		/** @var list<array<string,mixed>> $rows */
		return $rows;
	}

	/**
	 * Values of the database as strings, e.g. the integers of SQLite and PostgreSQL vs. the strings of MySQL
	 * @template K of array-key
	 * @param array<K,mixed> $values
	 * @return array<K,string>
	 */
	protected static function strings(array $values): array {
		return array_map(static fn(mixed $value): string => is_scalar($value) || $value === null ? (string)$value : '', $values);
	}

	/**
	 * Values of the database as integers
	 * @template K of array-key
	 * @param array<K,mixed> $values
	 * @return array<K,int>
	 */
	protected static function ints(array $values): array {
		return array_map(static fn(mixed $value): int => is_numeric($value) ? (int)$value : -1, $values);
	}

	/**
	 * Entries of a feed, by GUID
	 * @return array<string,array<string,mixed>>
	 */
	protected static function entriesOfFeed(string $user, string $feedUrl): array {
		$feedUrl = Minz_Helper::htmlspecialchars_utf8($feedUrl);	// HTML-encoded in database
		$entries = [];
		$content = self::$dbType === 'mysql' ? 'UNCOMPRESS(e.content_bin)' : 'e.content';	// Compressed in MySQL
		$rows = self::query($user, "SELECT e.*, {$content} AS content FROM {entry} e INNER JOIN {feed} f ON e.id_feed = f.id " .
			'WHERE f.url = ? ORDER BY e.date, e.id', [$feedUrl]);
		foreach ($rows as $row) {
			$entries[(string)(is_scalar($row['guid']) ? $row['guid'] : '')] = $row;
		}
		return $entries;
	}

	/** @return array<string,mixed> */
	protected static function feed(string $user, string $feedUrl): array {
		$feedUrl = Minz_Helper::htmlspecialchars_utf8($feedUrl);
		$rows = self::query($user, 'SELECT * FROM {feed} WHERE url = ?', [$feedUrl]);
		self::assertCount(1, $rows, 'Feed not found: ' . $feedUrl);
		return $rows[0];
	}

	private static function copyDirectory(string $from, string $to): void {
		mkdir($to, 0777, true);
		$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
		foreach ($iterator as $file) {
			/** @var SplFileInfo $file */
			$target = $to . substr($file->getPathname(), strlen($from));
			$file->isDir() ? mkdir($target) : copy($file->getPathname(), $target);
		}
	}

	protected static function removeDirectory(string $path): void {
		$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
		foreach ($iterator as $file) {
			/** @var SplFileInfo $file */
			$file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
		}
		rmdir($path);
	}
}

/** Minimal HTTP client keeping the cookies of the session (PHP’s `http://` stream wrapper is disabled by FreshRSS) */
final class IntegrationHttpClient {
	/** @var array<string,string> Cookies without a `path` attribute, i.e. for the current directory */
	public array $cookies = [];

	/**
	 * @param array<string,string|CURLFile>|string|null $data Form fields (sent as `application/x-www-form-urlencoded`,
	 *  or as `multipart/form-data` with a file), or a raw body
	 * @param non-empty-string $method
	 * @param list<string> $headers
	 * @return array{status:int,headers:array<string,string>,body:string}
	 */
	public function request(string $method, string $url, array|string|null $data = null, array $headers = []): array {
		$curl = curl_init($url);
		if ($curl === false) {
			throw new RuntimeException('Invalid URL: ' . $url);
		}
		$responseHeaders = [];
		if ($this->cookies !== []) {
			$headers[] = 'Cookie: ' . implode('; ', array_map(fn(string $name, string $value): string => $name . '=' . $value,
				array_keys($this->cookies), $this->cookies));
		}
		curl_setopt_array($curl, [
			CURLOPT_CUSTOMREQUEST => $method,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_TIMEOUT => 60,
			CURLOPT_HEADERFUNCTION => function (CurlHandle $curl, string $header) use (&$responseHeaders): int {
				if (preg_match('/^([\w-]+):\s*(.*?)\s*$/', $header, $matches) === 1) {
					$name = strtolower($matches[1]);
					if ($name === 'set-cookie' && preg_match('/^([^=]+)=([^;]*)/', $matches[2], $cookie) === 1) {
						// Like browsers, a cookie with another path is another cookie (FreshRSS deletes its legacy cookie of path `/i/`)
						if (preg_match('/;\\s*path=[^;]+/i', $matches[2]) === 1) {
							return strlen($header);
						}
						if ($cookie[2] === 'deleted' || preg_match('/expires=Thu, 01 Jan 1970/i', $matches[2]) === 1) {
							unset($this->cookies[$cookie[1]]);
						} else {
							$this->cookies[$cookie[1]] = $cookie[2];
						}
					}
					$responseHeaders[$name] = $matches[2];
				}
				return strlen($header);
			},
		]);
		if ($data !== null) {
			$withFile = is_array($data) && array_filter($data, static fn($value): bool => $value instanceof CURLFile) !== [];
			curl_setopt($curl, CURLOPT_POSTFIELDS, is_array($data) && !$withFile ? http_build_query($data) : $data);
		}
		$body = curl_exec($curl);
		if (!is_string($body)) {
			throw new RuntimeException('HTTP request failed: ' . $method . ' ' . $url . ': ' . curl_error($curl));
		}
		return ['status' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'headers' => $responseHeaders, 'body' => $body];
	}
}
