<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\Depends;

require_once __DIR__ . '/IntegrationTestCase.php';

/**
 * Request dispatch of Minz through `p/i/index.php`, at the HTTP level (no browser):
 * login with CSRF, a few controller actions, and their effect in the database.
 */
final class WebTest extends IntegrationTestCase {
	protected static bool $webServer = true;

	private static IntegrationHttpClient $client;

	#[\Override]
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		self::cliOk('create-user.php', ['user' => 'web', 'password' => 'web-password', 'token' => 'web-token-1234567890', 'no-default-feeds' => true]);
		self::$client = new IntegrationHttpClient();
	}

	/**
	 * @param 'GET'|'POST' $method
	 * @param array<string,string|CURLFile>|null $data
	 * @return array{status:int,headers:array<string,string>,body:string}
	 */
	private static function request(string $method, string $query, ?array $data = null, ?IntegrationHttpClient $client = null): array {
		$response = ($client ?? self::$client)->request($method, self::$freshrssUrl . '/i/' . $query, $data);
		self::assertNoPhpError($response['body'], $method . ' ' . $query);
		return $response;
	}

	/** The CSRF token of the session, from a page with a form */
	private static function csrf(?IntegrationHttpClient $client = null, string $query = '?c=auth&a=login'): string {
		$response = self::request('GET', $query, null, $client);
		// In the JSON variables of the page
		self::assertSame(1, preg_match('/"csrf":"([0-9a-f]+)"/', $response['body'], $matches),
			$response['status'] . ' ' . ($response['headers']['location'] ?? '') . ' ' . substr($response['body'], 0, 300));
		return $matches[1];
	}

	/** @param array{status:int,headers:array<string,string>,body:string} $response */
	private static function assertRedirect(array $response, string $expectedQuery = '', string $message = ''): void {
		self::assertContains($response['status'], [301, 302, 303], $message . ' ' . substr($response['body'], 0, 1000));
		self::assertStringContainsString($expectedQuery, $response['headers']['location'] ?? '', $message);
	}

	/**
	 * An error, either with its HTTP status, or as a redirection to the error page by `Minz_Error::error()`
	 * @param array{status:int,headers:array<string,string>,body:string} $response
	 */
	private static function assertError(int $code, array $response, string $message = ''): void {
		if ($response['status'] !== $code) {
			self::assertRedirect($response, 'c=error&code=' . $code, $message);
		}
	}

	public function testAnonymousAccess(): void {
		$login = self::request('GET', '');
		self::assertSame(200, $login['status']);
		self::assertStringContainsString('name="passwordPlain"', $login['body'], 'Login form instead of the articles');
		self::assertStringContainsString("default-src 'self'", $login['headers']['content-security-policy'] ?? '');

		// Unknown controller or action
		self::assertError(404, self::request('GET', '?c=nothing'));
		self::assertError(404, self::request('GET', '?c=index&a=nothing'));
		// Not without login
		self::assertError(403, self::request('GET', '?c=configure&a=display'));
	}

	/** The methods `firstAction()` and `lastAction()` of the controllers are called around each action, but are not actions */
	public function testLifecycleMethodsAreNotActions(): void {
		$response = self::request('GET', '?c=index&a=first');
		self::skipIfKnownBug($response['status'] === 200, 'Minz dispatches `a=first` and `a=last` to `firstAction()` and `lastAction()`');
		self::assertError(404, $response);
		self::assertError(404, self::request('GET', '?c=index&a=last'));
	}

	public function testLogin(): void {
		$client = new IntegrationHttpClient();
		$csrf = self::csrf($client);
		self::assertError(403, self::request('POST', '?c=auth&a=login', ['username' => 'web', 'passwordPlain' => 'web-password'], $client), 'No CSRF token');
		self::assertError(403, self::request('POST', '?c=auth&a=login', ['_csrf' => $csrf, 'username' => 'web', 'passwordPlain' => 'wrong'], $client));
		self::assertError(403, self::request('POST', '?c=auth&a=login', ['_csrf' => $csrf, 'username' => 'nobody', 'passwordPlain' => 'wrong'], $client));
		// A session is required: the login page sets it
		self::assertError(403, self::request('POST', '?c=auth&a=login', ['_csrf' => $csrf, 'username' => 'web', 'passwordPlain' => 'web-password']));

		$csrf = self::csrf(self::$client);
		$response = self::request('POST', '?c=auth&a=login', ['_csrf' => $csrf, 'username' => 'web', 'passwordPlain' => 'web-password']);
		self::assertRedirect($response);
		$index = self::request('GET', '');
		self::assertSame(200, $index['status']);
		self::assertStringContainsString('web', $index['body']);
		self::assertNotSame($csrf, self::csrf(self::$client, ''), 'New CSRF token after login');
	}

	#[Depends('testLogin')]
	public function testSubscribe(): void {
		$feedUrl = self::$fixturesUrl . '/feeds/rss.xml';
		$csrf = self::csrf(self::$client, '?c=subscription&a=add');
		self::assertError(403, self::request('POST', '?c=feed&a=add', ['url_rss' => $feedUrl, 'category' => '1']), 'No CSRF token');
		self::assertSame([], self::query('web', 'SELECT id FROM {feed}'));

		$response = self::request('POST', '?c=feed&a=add', ['_csrf' => $csrf, 'url_rss' => $feedUrl, 'category' => '1']);
		self::assertRedirect($response, 'c=subscription');
		self::assertCount(3, self::entriesOfFeed('web', $feedUrl), 'Refreshed when added');

		// Feed autodiscovery from a Web page
		$response = self::request('POST', '?c=feed&a=add', ['_csrf' => $csrf, 'url_rss' => self::$fixturesUrl . '/pages/index.html', 'category' => '1']);
		self::assertRedirect($response);
		self::assertCount(1, self::query('web', 'SELECT id FROM {feed}'), 'Already subscribed to the discovered feed');

		$response = self::request('POST', '?c=feed&a=add', ['_csrf' => $csrf, 'url_rss' => self::$fixturesUrl . '/feeds/atom.xml', 'category' => '1']);
		self::assertRedirect($response);
		self::assertCount(2, self::query('web', 'SELECT id FROM {feed}'));

		$feedId = self::feed('web', $feedUrl)['id'] ?? null;
		self::assertIsScalar($feedId);
		$page = self::request('GET', '?get=f_' . $feedId);
		self::assertSame(200, $page['status']);
		self::assertStringContainsString('Second RSS item: Ampersand &amp; &lt;tags&gt;', $page['body']);
	}

	#[Depends('testSubscribe')]
	public function testMarkAsReadAndFavourite(): void {
		$csrf = self::csrf(self::$client, '?c=subscription&a=add');
		$entry = self::query('web', "SELECT id FROM {entry} WHERE guid = 'rss-1'")[0]['id'] ?? null;
		self::assertIsScalar($entry);
		$response = self::request('POST', '?c=entry&a=read&ajax=1&id=' . $entry, ['_csrf' => $csrf]);
		self::assertSame(200, $response['status'], $response['body']);
		$response = self::request('POST', '?c=entry&a=bookmark&ajax=1&id=' . $entry, ['_csrf' => $csrf]);
		self::assertSame(200, $response['status'], $response['body']);
		self::assertEquals([['is_read' => 1, 'is_favorite' => 1]], self::query('web', 'SELECT is_read, is_favorite FROM {entry} WHERE id = ?', [(string)$entry]));

		self::assertError(403, self::request('POST', '?c=entry&a=read&ajax=1&id=' . $entry . '&is_read=0'), 'No CSRF token');
		self::assertRedirect(self::request('POST', '?c=entry&a=read&get=a', ['_csrf' => $csrf]));
		self::assertEquals([['n' => 0]], self::query('web', 'SELECT COUNT(*) AS n FROM {entry} WHERE is_read = 0'));
	}

	#[Depends('testMarkAsReadAndFavourite')]
	public function testExportImport(): void {
		$csrf = self::csrf(self::$client, '?c=importExport&a=index');
		$response = self::request('POST', '?c=importExport&a=export', ['_csrf' => $csrf, 'export_opml' => '1']);
		self::assertSame(200, $response['status']);
		$opml = simplexml_load_string($response['body']);
		self::assertNotFalse($opml, $response['body']);
		self::assertCount(2, $opml->xpath('//outline[@xmlUrl]') ?: []);

		$response = self::request('POST', '?c=importExport&a=export', ['_csrf' => $csrf, 'export_opml' => '1', 'export_starred' => '1']);
		self::assertSame(200, $response['status']);
		self::assertStringContainsString('application/zip', $response['headers']['content-type'] ?? '');
		$zipFile = self::$tmpPath . '/web.zip';
		file_put_contents($zipFile, $response['body']);
		$zip = new ZipArchive();
		self::assertTrue($zip->open($zipFile));
		self::assertSame(2, $zip->numFiles);
		$zip->close();

		$response = self::request('POST', '?c=importExport&a=import', ['_csrf' => $csrf,
			'file' => new CURLFile(self::fixtureFile('opml/nested.opml'), 'text/x-opml', 'nested.opml')]);
		self::assertRedirect($response);
		self::assertCount(4, self::query('web', 'SELECT id FROM {feed}'), 'dates.xml and enclosures.xml added');
	}

	#[Depends('testSubscribe')]
	public function testRssOutputWithToken(): void {
		self::cli('actualize-user.php', ['user' => 'web']);
		$client = new IntegrationHttpClient();
		self::assertError(403, self::request('GET', '?a=rss&user=web&token=wrong', null, $client));
		$response = self::request('GET', '?a=rss&user=web&token=web-token-1234567890&get=a&state=3', null, $client);	// Read and unread
		self::assertSame(200, $response['status']);
		self::assertStringContainsString('application/rss+xml', $response['headers']['content-type'] ?? '');
		$rss = simplexml_load_string($response['body']);
		self::assertNotFalse($rss, $response['body']);
		self::assertGreaterThanOrEqual(3, count($rss->xpath('/rss/channel/item') ?: []));
		self::assertContains('Second RSS item: Ampersand & <tags>', array_map(strval(...), $rss->xpath('//item/title') ?: []));
	}

	#[Depends('testLogin')]
	public function testAdminOnlyAndReauthentication(): void {
		self::assertError(403, self::request('GET', '?c=user&a=manage'), 'Not an administrator');

		$admin = new IntegrationHttpClient();
		$csrf = self::csrf($admin);
		self::assertRedirect(self::request('POST', '?c=auth&a=login', ['_csrf' => $csrf, 'username' => 'admin', 'passwordPlain' => 'admin-password'], $admin));
		self::assertRedirect(self::request('GET', '?c=user&a=manage', null, $admin), 'c=auth&a=reauth');
	}

	#[Depends('testExportImport')]
	public function testLogout(): void {
		$csrf = self::csrf(self::$client, '');
		self::assertRedirect(self::request('POST', '?c=auth&a=logout', ['_csrf' => $csrf]));
		self::assertStringContainsString('name="passwordPlain"', self::request('GET', '')['body']);
		self::assertError(403, self::request('GET', '?c=configure&a=display'));
	}
}
