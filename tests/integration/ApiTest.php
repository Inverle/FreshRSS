<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\Depends;

require_once __DIR__ . '/IntegrationTestCase.php';

/** The Google Reader and Fever APIs over HTTP, with an API password */
final class ApiTest extends IntegrationTestCase {
	protected static bool $webServer = true;
	protected static array $installOptions = ['api-enabled' => true];

	private static string $greader = '';
	private static string $auth = '';

	#[\Override]
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		self::cliOk('create-user.php', ['user' => 'api', 'password' => 'api-web-password', 'api-password' => 'api-password', 'no-default-feeds' => true]);
		self::cliOk('import-for-user.php', ['user' => 'api', 'filename' => self::fixtureFile('opml/basic.opml')]);
		self::cliOk('actualize-user.php', ['user' => 'api']);
		self::$greader = self::$freshrssUrl . '/api/greader.php';
	}

	/**
	 * @param 'GET'|'POST' $method
	 * @param array<string,string>|string|null $data
	 * @return array{status:int,headers:array<string,string>,body:string}
	 */
	private static function greader(string $method, string $path, array|string|null $data = null): array {
		$response = (new IntegrationHttpClient())->request($method, self::$greader . $path, $data, ['Authorization: GoogleLogin auth=' . self::$auth]);
		self::assertNoPhpError($response['body'], $path);
		return $response;
	}

	/** @return array<mixed> */
	private static function greaderJson(string $path): array {
		$response = self::greader('GET', $path);
		self::assertSame(200, $response['status'], $path . ': ' . $response['body']);
		$json = json_decode($response['body'], true);
		self::assertIsArray($json, $response['body']);
		return $json;
	}

	public function testApiPageAndHealthCheck(): void {
		$response = (new IntegrationHttpClient())->request('GET', self::$freshrssUrl . '/api/');
		self::assertSame(200, $response['status']);
		self::assertStringContainsString('greader.php', $response['body']);
		self::assertSame('', self::cliOk('health.php', ['--url=' . self::$freshrssUrl . '/api/']));
		self::assertNotSame(0, self::cli('health.php', ['--url=' . self::$freshrssUrl . '/i/'])['exit'], 'Not the API page');
	}

	public function testGReaderLogin(): void {
		$client = new IntegrationHttpClient();
		self::assertSame(401, $client->request('POST', self::$greader . '/accounts/ClientLogin', ['Email' => 'api', 'Passwd' => 'api-web-password'])['status'],
			'The Web password is not the API password');
		self::assertSame(401, $client->request('GET', self::$greader . '/reader/api/0/subscription/list?output=json')['status']);
		$response = $client->request('POST', self::$greader . '/accounts/ClientLogin', ['Email' => 'api', 'Passwd' => 'api-password']);
		self::assertSame(200, $response['status']);
		self::assertMatchesRegularExpression('#^SID=(api/[0-9a-f]{40})\nLSID=null\nAuth=\1\n$#', $response['body']);
		self::$auth = substr(explode("\n", $response['body'])[0], 4);

		$invalid = $client->request('GET', self::$greader . '/reader/api/0/subscription/list?output=json', null,
			['Authorization: GoogleLogin auth=api/' . str_repeat('0', 40)]);
		self::assertSame(401, $invalid['status']);
	}

	#[Depends('testGReaderLogin')]
	public function testGReaderSubscriptionsAndTags(): void {
		$subscriptions = self::greaderJson('/reader/api/0/subscription/list?output=json')['subscriptions'] ?? null;
		self::assertIsArray($subscriptions);
		$urls = array_column($subscriptions, 'url');
		sort($urls);
		self::assertSame([self::$fixturesUrl . '/feeds/atom.xml', self::$fixturesUrl . '/feeds/jsonfeed.json', self::$fixturesUrl . '/feeds/rss.xml'], $urls);
		$rss = array_values(array_filter($subscriptions, fn(mixed $s): bool => is_array($s) && $s['url'] === self::$fixturesUrl . '/feeds/rss.xml'))[0] ?? null;
		self::assertIsArray($rss);
		self::assertSame('Fixture RSS', $rss['title']);
		self::assertSame([['id' => 'user/-/label/Fixtures', 'label' => 'Fixtures']], $rss['categories']);

		$tags = self::greaderJson('/reader/api/0/tag/list?output=json')['tags'] ?? null;
		self::assertIsArray($tags);
		self::assertContains('user/-/state/com.google/starred', array_column($tags, 'id'));
		self::assertContains('user/-/label/Fixtures', array_column($tags, 'id'));

		$unread = self::greaderJson('/reader/api/0/unread-count?output=json');
		self::assertSame(8, $unread['max'] ?? null);

		$export = self::greader('GET', '/reader/api/0/subscription/export');
		self::assertSame(200, $export['status']);
		self::assertStringContainsString('xmlUrl="' . self::$fixturesUrl . '/feeds/rss.xml"', $export['body']);
	}

	#[Depends('testGReaderLogin')]
	public function testGReaderStreamAndEditTag(): void {
		$stream = self::greaderJson('/reader/api/0/stream/contents/reading-list?n=50');
		self::assertIsArray($stream['items']);
		self::assertCount(8, $stream['items']);
		$items = array_column($stream['items'], null, 'title');
		self::assertIsArray($items['First RSS item'] ?? null);
		$item = $items['First RSS item'];
		self::assertSame(1704103200, $item['published']);
		self::assertSame([['href' => self::$fixturesUrl . '/pages/article-1.html']], $item['canonical']);
		self::assertIsArray($item['origin']);
		self::assertSame('Fixture RSS', $item['origin']['title']);
		self::assertIsString($item['id']);
		self::assertStringStartsWith('tag:google.com,2005:reader/item/', $item['id']);

		$ids = self::greaderJson('/reader/api/0/stream/items/ids?s=user/-/state/com.google/reading-list&n=50')['itemRefs'] ?? null;
		self::assertIsArray($ids);
		self::assertCount(8, $ids);

		$token = self::greader('GET', '/reader/api/0/token');
		self::assertSame(200, $token['status']);
		$token = trim($token['body']);
		$wrongToken = ['T' => 'wrong', 'i' => $item['id'], 'a' => 'user/-/state/com.google/read'];
		self::assertSame(401, self::greader('POST', '/reader/api/0/edit-tag', $wrongToken)['status']);

		$response = self::greader('POST', '/reader/api/0/edit-tag', 'T=' . $token . '&i=' . rawurlencode($item['id']) .
			'&a=user/-/state/com.google/read&a=user/-/state/com.google/starred');
		self::assertSame([200, 'OK'], [$response['status'], $response['body']]);
		$entry = self::query('api', "SELECT is_read, is_favorite FROM {entry} WHERE guid = 'rss-1'")[0] ?? [];
		self::assertEquals(['is_read' => 1, 'is_favorite' => 1], $entry);

		$starred = self::greaderJson('/reader/api/0/stream/contents/user/-/state/com.google/starred');
		self::assertIsArray($starred['items']);
		self::assertSame(['First RSS item'], array_column($starred['items'], 'title'));
		self::assertSame(7, self::greaderJson('/reader/api/0/unread-count?output=json')['max'] ?? null);

		// A label
		$response = self::greader('POST', '/reader/api/0/edit-tag', ['T' => $token, 'i' => $item['id'], 'a' => 'user/-/label/My label']);
		self::assertSame(200, $response['status']);
		self::assertSame([['name' => 'My label']], self::query('api', 'SELECT name FROM {tag}'));

		$response = self::greader('POST', '/reader/api/0/mark-all-as-read', ['T' => $token, 's' => 'user/-/label/Fixtures']);
		self::assertSame([200, 'OK'], [$response['status'], $response['body']]);
		self::assertSame(2, self::greaderJson('/reader/api/0/unread-count?output=json')['max'] ?? null, 'The JSON Feed is not in that category');
	}

	#[Depends('testGReaderStreamAndEditTag')]
	public function testGReaderEditSubscriptions(): void {
		$token = trim(self::greader('GET', '/reader/api/0/token')['body']);
		$feedId = self::feed('api', self::$fixturesUrl . '/feeds/atom.xml')['id'];
		self::assertIsScalar($feedId);
		$response = self::greader('POST', '/reader/api/0/subscription/edit',
			['T' => $token, 'ac' => 'edit', 's' => 'feed/' . $feedId, 't' => 'Renamed', 'a' => 'user/-/label/New category']);
		self::assertSame(200, $response['status'], $response['body']);
		$feed = self::query('api', 'SELECT f.name, c.name AS category FROM {feed} f INNER JOIN {category} c ON f.category = c.id WHERE f.id = ?', [(int)$feedId]);
		self::assertSame([['name' => 'Renamed', 'category' => 'New category']], $feed);

		$response = self::greader('POST', '/reader/api/0/subscription/quickadd', ['T' => $token, 'quickadd' => self::$fixturesUrl . '/feeds/dates.xml']);
		self::assertSame(200, $response['status'], $response['body']);
		$json = json_decode($response['body'], true);
		self::assertIsArray($json);
		self::assertSame(self::$fixturesUrl . '/feeds/dates.xml', $json['query'] ?? null);
		self::assertSame(1, $json['numResults'] ?? null);
		self::assertCount(5, self::entriesOfFeed('api', self::$fixturesUrl . '/feeds/dates.xml'), 'Refreshed when added');

		$response = self::greader('POST', '/reader/api/0/subscription/edit', ['T' => $token, 'ac' => 'unsubscribe', 's' => 'feed/' . $feedId]);
		self::assertSame(200, $response['status']);
		self::assertSame([], self::query('api', 'SELECT id FROM {feed} WHERE id = ?', [(int)$feedId]));
		self::assertSame([], self::query('api', 'SELECT id FROM {entry} WHERE id_feed = ?', [(int)$feedId]));
	}

	/**
	 * @param array<string,string> $data
	 * @return array<string,mixed>
	 */
	private static function fever(string $query, array $data = []): array {
		$response = (new IntegrationHttpClient())->request('POST', self::$freshrssUrl . '/api/fever.php?api&' . $query,
			$data + ['api_key' => md5('api:api-password')]);
		self::assertSame(200, $response['status']);
		self::assertNoPhpError($response['body'], $query);
		$json = json_decode($response['body'], true);
		self::assertIsArray($json, $response['body']);
		/** @var array<string,mixed> $json */
		return $json;
	}

	public function testFever(): void {
		self::assertSame(['api_version' => 4, 'auth' => 0], self::fever('', ['api_key' => md5('api:wrong')]));
		$reply = self::fever('');
		self::assertSame(4, $reply['api_version']);
		self::assertSame(1, $reply['auth']);
		self::assertIsInt($reply['last_refreshed_on_time']);

		$feeds = self::fever('feeds')['feeds'];
		self::assertIsArray($feeds);
		self::assertContains(self::$fixturesUrl . '/feeds/rss.xml', array_column($feeds, 'url'));
		$groups = self::fever('groups')['groups'];
		self::assertIsArray($groups);
		self::assertContains('Fixtures', array_column($groups, 'title'));

		$items = self::fever('items');
		self::assertIsArray($items['items']);
		self::assertIsInt($items['total_items']);
		self::assertCount($items['total_items'], $items['items']);
		$item = array_values(array_filter($items['items'],
			static fn(mixed $i): bool => is_array($i) && is_string($i['title']) && str_starts_with($i['title'], 'Second RSS')))[0] ?? null;
		self::assertIsArray($item);
		self::assertSame('Second RSS item: Ampersand ＆ ＜tags＞', $item['title'], 'HTML special characters replaced by look-alike characters');
		self::assertSame(self::$fixturesUrl . '/pages/article-2.html', $item['url']);
		self::assertSame(1704189600, $item['created_on_time']);
		self::assertIsScalar($item['id']);
		$id = (string)$item['id'];

		$reply = self::fever('mark=item&as=saved&id=' . $id);
		self::assertIsString($reply['saved_item_ids']);
		self::assertContains($id, explode(',', $reply['saved_item_ids']));
		$reply = self::fever('mark=item&as=read&id=' . $id);
		self::assertIsString($reply['unread_item_ids']);
		self::assertNotContains($id, explode(',', $reply['unread_item_ids']));
		self::assertEquals([['is_read' => 1, 'is_favorite' => 1]], self::query('api', "SELECT is_read, is_favorite FROM {entry} WHERE guid = 'rss-2'"));
		$reply = self::fever('mark=item&as=unread&id=' . $id);
		self::assertIsString($reply['unread_item_ids']);
		self::assertContains($id, explode(',', $reply['unread_item_ids']));
	}

	public function testApiDisabled(): void {
		self::cliOk('reconfigure.php', ['--api-enabled=false']);
		try {
			$response = (new IntegrationHttpClient())->request('POST', self::$greader . '/accounts/ClientLogin', ['Email' => 'api', 'Passwd' => 'api-password']);
			self::assertSame(503, $response['status']);
			$response = (new IntegrationHttpClient())->request('POST', self::$freshrssUrl . '/api/fever.php?api', ['api_key' => md5('api:api-password')]);
			self::assertStringNotContainsString('"auth":1', $response['body']);
		} finally {
			self::cliOk('reconfigure.php', ['--api-enabled=true']);
		}
	}
}
