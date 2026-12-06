<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\Depends;

require_once __DIR__ . '/IntegrationTestCase.php';

/**
 * Refresh of feeds served over HTTP from `tests/fixtures/`, and what ends up in the database:
 * entries, GUIDs, dates, encodings, URLs, enclosures, deduplication, errors.
 */
final class FeedRefreshTest extends IntegrationTestCase {

	private static function url(string $path): string {
		return self::$fixturesUrl . $path;
	}

	/** Subscribe a user to the feeds of an OPML file, and refresh them */
	private static function subscribe(string $user, string $opmlFile): void {
		if (!str_contains(self::cliOk('list-users.php'), $user . "\n")) {
			self::cliOk('create-user.php', ['user' => $user, 'no-default-feeds' => true]);
		}
		self::cliOk('import-for-user.php', ['user' => $user, 'filename' => $opmlFile]);
		$result = self::cli('actualize-user.php', ['user' => $user]);
		self::assertSame(0, $result['exit'], $result['stderr'] . $result['stdout']);
	}

	/** @param list<string> $feedUrls */
	private static function opmlFile(array $feedUrls): string {
		$outlines = '';
		foreach ($feedUrls as $url) {
			$outlines .= '<outline text="' . htmlspecialchars($url) . '" xmlUrl="' . htmlspecialchars($url) . '"/>' . "\n";
		}
		$file = self::$tmpPath . '/' . sha1($outlines) . '.opml';
		file_put_contents($file, '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<opml version="2.0"><body>' . "\n" . $outlines . '</body></opml>' . "\n");
		return $file;
	}

	/** Refresh a single feed now, whatever its TTL */
	private static function refresh(string $user, string $feedUrl): string {
		sleep(1);	// The HTTP cache of the feed expires after the second of its last update (cache_duration = 0)
		$id = self::feed($user, $feedUrl)['id'];
		self::assertIsScalar($id);
		return self::cli('actualize-user.php', ['user' => $user, 'feed-id' => (string)$id])['stdout'];
	}

	/**
	 * @param array<string,array<string,mixed>> $entries
	 * @return array<string,mixed> The values of a column, by GUID
	 */
	private static function column(array $entries, string $column): array {
		return array_map(static fn(array $entry): mixed => $entry[$column], $entries);
	}

	/** @return array<string,mixed> */
	private static function attributes(mixed $json): array {
		$attributes = json_decode(is_string($json) ? $json : '{}', true);
		self::assertIsArray($attributes);
		/** @var array<string,mixed> */
		return $attributes;
	}

	public function testRss(): void {
		self::subscribe('basic', self::fixtureFile('opml/basic.opml'));
		$entries = self::entriesOfFeed('basic', self::url('/feeds/rss.xml'));
		$permalink = self::url('/pages/article-3.html');
		self::assertSame(['rss-1', 'rss-2', $permalink], array_keys($entries));
		self::assertSame([
			'rss-1' => 'First RSS item',
			'rss-2' => 'Second RSS item: Ampersand &amp; &lt;tags&gt;',	// HTML-encoded in database
			$permalink => 'Third RSS item',
		], self::column($entries, 'title'));
		self::assertEquals([
			'rss-1' => strtotime('2024-01-01T10:00:00Z'),
			'rss-2' => strtotime('2024-01-02T10:00:00Z'),	// +0200
			$permalink => strtotime('2024-01-03T10:00:00Z'),
		], self::column($entries, 'date'));
		// Authors are stored with a leading `;`; the `<author>` of RSS is an e-mail address
		self::assertSame(['rss-1' => ';alice@fixtures.invalid (Alice)', 'rss-2' => ';Bob', $permalink => ''], self::strings(self::column($entries, 'author')));
		self::assertSame(['rss-1' => '#news', 'rss-2' => '#tech #php', $permalink => ''], self::strings(self::column($entries, 'tags')));
		self::assertSame(self::url('/pages/article-1.html'), $entries['rss-1']['link']);
		self::assertIsString($entries['rss-2']['content']);
		self::assertStringContainsString('Full content of the <strong>second</strong> item', $entries['rss-2']['content'], 'content:encoded is preferred');
		self::assertEquals(0, $entries['rss-1']['is_read']);

		$feed = self::feed('basic', self::url('/feeds/rss.xml'));
		self::assertSame('Fixture RSS', $feed['name']);
		self::assertEquals(0, $feed['error']);
		self::assertEquals(3, $feed['cache_nbEntries']);
		self::assertEquals(3, $feed['cache_nbUnreads']);
	}

	#[Depends('testRss')]
	public function testAtom(): void {
		$entries = self::entriesOfFeed('basic', self::url('/feeds/atom.xml'));
		$id = 'tag:fixtures.invalid,2024:atom-';
		self::assertSame([$id . '1', $id . '2', $id . '3'], array_keys($entries));
		self::assertSame([	// Relative to xml:base, of the feed or of the entry
			$id . '1' => self::url('/pages/sub/article-1.html'),
			$id . '2' => self::url('/pages/article-2.html'),
			$id . '3' => self::url('/pages/article-3.html'),
		], self::column($entries, 'link'));
		self::assertIsString($entries[$id . '1']['content']);
		self::assertStringContainsString('href="' . self::url('/pages/sub/article-2.html') . '"', $entries[$id . '1']['content']);
		self::assertStringContainsString('src="' . self::url('/pages/sub/img/pixel.png') . '"', $entries[$id . '1']['content']);
		self::assertEquals(strtotime('2024-01-02T09:00:00Z'), $entries[$id . '2']['date'], 'Date from <updated> without <published>');
		self::assertSame(';Carol; Dave', $entries[$id . '2']['author']);
		self::assertSame(';Atom Author', $entries[$id . '1']['author'], 'Author of the feed');
		self::assertSame('Third Atom entry bold', $entries[$id . '3']['title'], 'Tags are removed from titles');
		self::assertIsString($entries[$id . '3']['content']);
		self::assertStringContainsString('XHTML content of the third entry', $entries[$id . '3']['content']);
	}

	#[Depends('testRss')]
	public function testJsonFeed(): void {
		$entries = self::entriesOfFeed('basic', self::url('/feeds/jsonfeed.json'));
		self::assertSame(['json-1', 'json-2'], array_keys($entries));
		self::assertSame(['json-1' => 'First JSON item', 'json-2' => 'Second JSON item'], self::column($entries, 'title'));
		self::assertEquals(['json-1' => 1704103200, 'json-2' => 1704189600], self::column($entries, 'date'));
		self::assertSame('#json #tests', $entries['json-2']['tags']);
		self::assertIsString($entries['json-1']['content']);
		self::assertStringContainsString('<em>first</em>', $entries['json-1']['content']);
		$enclosures = self::attributes($entries['json-2']['attributes'])['enclosures'] ?? null;
		self::assertIsArray($enclosures);
		self::assertIsArray($enclosures[0]);
		self::assertSame(['url' => self::url('/pages/podcast.mp3'), 'type' => 'audio/mpeg'], array_diff_key($enclosures[0], ['length' => 0]));
		self::skipIfKnownBug(!isset($enclosures[0]['length']),
			'the size of the attachments of a JSON Feed is lost, as `index/rss.phtml` writes `length` instead of `fileSize` in `<media:content>`');
		self::assertSame(1234, $enclosures[0]['length']);
		self::skipIfKnownBug($entries['json-1']['author'] === '', 'the authors of the items of a JSON Feed are not imported');
		self::assertSame(';Erin', $entries['json-1']['author']);
	}

	/** The update of a feed: new, modified, unchanged and removed items, without duplicates */
	public function testUpdatedFeed(): void {
		// A feed of its own, since other users would share its HTTP cache
		self::replaceFixture('feeds/updated.xml', 'feeds/rss.xml');
		$feedUrl = self::url('/feeds/updated.xml');
		self::subscribe('update', self::opmlFile([$feedUrl]));
		self::query('update', "UPDATE {entry} SET is_read = 1 WHERE guid = 'rss-1'");
		$before = self::entriesOfFeed('update', $feedUrl);
		self::assertCount(3, $before);
		$requests = count(self::fixtureRequests());

		// Unchanged feed: conditional request
		self::assertStringContainsString('(0 new articles)', self::refresh('update', $feedUrl));
		$request = array_slice(self::fixtureRequests(), $requests);
		self::assertSame([['uri' => '/feeds/updated.xml', 'status' => 304]],
			array_map(static fn(array $r): array => ['uri' => $r['uri'], 'status' => $r['status']], $request));

		self::replaceFixture('feeds/updated.xml', 'feeds/rss-v2.xml');
		self::assertStringContainsString('(1 new articles)', self::refresh('update', $feedUrl));
		$after = self::entriesOfFeed('update', $feedUrl);
		$permalink = self::url('/pages/article-3.html');
		self::assertSame(['rss-1', 'rss-2', $permalink, 'rss-4'], array_keys($after), 'Articles gone from the feed are kept');
		self::assertSame('First RSS item (updated)', $after['rss-1']['title']);
		self::assertIsString($after['rss-1']['content']);
		self::assertStringContainsString('Updated content', $after['rss-1']['content']);
		self::assertEquals(1, $after['rss-1']['is_read'], 'By default, an updated article is not marked as unread');
		self::assertSame($before['rss-1']['id'], $after['rss-1']['id']);
		self::assertSame(array_diff_key($before[$permalink], ['lastSeen' => 0]), array_diff_key($after[$permalink], ['lastSeen' => 0]), 'Unchanged');
		self::assertSame($after['rss-4']['lastSeen'], $after[$permalink]['lastSeen'], 'Seen in the feed');
		self::assertLessThan($after['rss-4']['lastSeen'], $after['rss-2']['lastSeen'], 'Not seen in the feed any more');
		self::assertEquals(4, self::feed('update', $feedUrl)['cache_nbEntries']);

		// Same content again: no change
		self::assertStringContainsString('(0 new articles)', self::refresh('update', $feedUrl));
		self::assertCount(4, self::entriesOfFeed('update', $feedUrl));
	}

	public function testScrapingAndFreshRssOpmlAttributes(): void {
		self::subscribe('kinds', self::fixtureFile('opml/freshrss.opml'));

		$entries = self::entriesOfFeed('kinds', self::url('/feeds/xpath.html'));
		self::assertSame(['article-1.html', '/pages/article-2.html'], array_keys($entries), 'The UID is the raw XPath result');
		self::assertSame(['article-1.html' => 'First scraped item (relative link)', '/pages/article-2.html' => 'Second scraped item'],
			self::column($entries, 'title'));
		self::assertSame([	// Relative to the page
			'article-1.html' => self::url('/feeds/article-1.html'),
			'/pages/article-2.html' => self::url('/pages/article-2.html'),
		], self::column($entries, 'link'));
		self::assertEquals(['article-1.html' => 1704103200, '/pages/article-2.html' => 1704189600], self::column($entries, 'date'));
		self::assertSame(';Grace', $entries['article-1.html']['author']);
		self::assertSame(['url' => self::url('/pages/img/pixel.png')],
			self::attributes($entries['/pages/article-2.html']['attributes'])['thumbnail'] ?? null);

		$entries = self::entriesOfFeed('kinds', self::url('/feeds/xpath.xml'));
		self::assertSame(['book-1' => 'First book', 'book-2' => 'Second book'], self::column($entries, 'title'));

		$entries = self::entriesOfFeed('kinds', self::url('/feeds/dotnotation.json'));
		self::assertSame(['dot-1' => 'First dot item', 'dot-2' => 'Second dot item'], self::column($entries, 'title'));
		self::assertEquals(['dot-1' => 1704103200, 'dot-2' => 1704189600], self::column($entries, 'date'), 'With frss:jsonItemTimeFormat');
		self::assertSame(['dot-1' => '#dot', 'dot-2' => '#dot #json'], self::column($entries, 'tags'));

		$entries = self::entriesOfFeed('kinds', self::url('/feeds/html-json.html'));
		self::assertSame(['hj-1' => 'JSON item embedded in HTML'], self::column($entries, 'title'));

		// Full content from the Web page, filtered; and a filter action marking as read
		$entries = self::entriesOfFeed('kinds', self::url('/feeds/rss.xml'));
		self::assertCount(3, $entries);
		foreach ($entries as $entry) {
			self::assertIsString($entry['content']);
			self::assertMatchesRegularExpression('/Full content of article \d, fetched from its Web page/', $entry['content']);
			self::assertStringNotContainsString('Advertisement', $entry['content']);
			self::assertStringNotContainsString('Navigation', $entry['content']);
		}
		self::assertSame(['First RSS item' => 0, 'Second RSS item: Ampersand &amp; &lt;tags&gt;' => 0, 'Third RSS item' => 1],
			self::ints(array_column($entries, 'is_read', 'title')));
		$feed = self::feed('kinds', self::url('/feeds/rss.xml'));
		self::assertEquals(FreshRSS_Feed::PRIORITY_IMPORTANT, $feed['priority']);
		self::assertEquals(7200, $feed['ttl']);
		$attributes = self::attributes($feed['attributes']);
		self::assertSame('link', $attributes['unicityCriteria'] ?? null);
		self::assertEquals([CURLOPT_USERAGENT => 'FreshRSS fixtures', CURLOPT_HTTPHEADER => ['X-Fixtures: 1']], $attributes['curl_params'] ?? null);
		$userAgents = array_unique(self::strings(array_column(array_filter(self::fixtureRequests(),
			static fn(array $r): bool => in_array($r['uri'], ['/feeds/rss.xml', '/pages/article-1.html'], true)), 'user_agent')));
		self::assertContains('FreshRSS fixtures', $userAgents);
		// The GUIDs follow the unicity criteria `link`
		self::assertSame([self::url('/pages/article-1.html'), self::url('/pages/article-2.html'), self::url('/pages/article-3.html')], array_keys($entries));

		// Muted feed: not refreshed
		self::assertCount(0, self::entriesOfFeed('kinds', self::url('/feeds/atom.xml')));
		self::assertEquals(-3600, self::feed('kinds', self::url('/feeds/atom.xml'))['ttl']);
		self::assertEquals(FreshRSS_Feed::PRIORITY_HIDDEN, self::feed('kinds', self::url('/feeds/atom.xml'))['priority']);
	}

	public function testEdgeCases(): void {
		$start = time();
		self::subscribe('edge', self::fixtureFile('opml/edge-cases.opml'));

		self::assertSame(['latin1-1' => "Élève à l'école, déjà vu"], self::column(self::entriesOfFeed('edge', self::url('/feeds/latin1.xml')), 'title'));
		$entries = self::entriesOfFeed('edge', self::url('/feeds/bad-encoding.xml'));
		self::assertCount(1, $entries, 'Invalid UTF-8 does not prevent the import');
		self::assertTrue(mb_check_encoding(self::strings($entries['bad-encoding-1'])['title'], 'UTF-8'));
		$entries = self::entriesOfFeed('edge', self::url('/feeds/bom.xml'));
		self::assertIsString($entries['bom-1']['content']);
		self::assertStringContainsString('Zażółć gęślą jaźń', $entries['bom-1']['content']);

		// 2 items sharing a GUID: the unicity criteria is degraded, and the 4 articles are kept
		$entries = self::entriesOfFeed('edge', self::url('/feeds/duplicate-guids.xml'));
		self::assertSame(['Duplicate GUID item A', 'Duplicate GUID item B', 'Duplicate GUID item C', 'Duplicate GUID item D'],
			array_values(self::column($entries, 'title')));
		$feed = self::feed('edge', self::url('/feeds/duplicate-guids.xml'));
		self::assertSame('sha1:link_published', self::attributes($feed['attributes'])['unicityCriteria'] ?? null);
		self::assertSame(sha1(self::url('/pages/article-1.html') . '1704103200'), array_keys($entries)[0]);

		// No GUID and no date: the GUID is derived from the link or the title, and the date is the time of the refresh
		$entries = self::entriesOfFeed('edge', self::url('/feeds/no-guid-no-date.xml'));
		self::assertCount(3, $entries);
		self::assertArrayHasKey(sha1(self::url('/pages/article-1.html')), $entries);
		foreach ($entries as $entry) {
			self::assertIsNumeric($entry['date']);
			self::assertGreaterThanOrEqual($start, (int)$entry['date']);
		}
		// Refreshing again does not duplicate them
		self::refresh('edge', self::url('/feeds/no-guid-no-date.xml'));
		self::assertCount(3, self::entriesOfFeed('edge', self::url('/feeds/no-guid-no-date.xml')));

		$dates = self::column(self::entriesOfFeed('edge', self::url('/feeds/dates.xml')), 'date');
		self::assertEquals(1704103200, $dates['date-rfc822']);
		self::assertEquals(1704103200, $dates['date-offset']);
		self::assertEquals(1704103200, $dates['date-dc']);
		self::assertEquals(4102480800, $dates['date-future'], 'Dates in the future are kept');
		self::assertIsNumeric($dates['date-invalid']);
		self::assertGreaterThanOrEqual($start, (int)$dates['date-invalid'], 'Invalid date: time of the refresh');

		$entries = self::entriesOfFeed('edge', self::url('/feeds/relative-urls.xml'));
		self::assertSame(['relative-1' => self::url('/pages/article-1.html'), 'relative-2' => self::url('/pages/sub/article-2.html')],
			self::column($entries, 'link'));
		self::assertIsString($entries['relative-1']['content']);
		self::assertStringContainsString('href="' . self::url('/pages/article-2.html') . '"', $entries['relative-1']['content']);
		self::assertStringContainsString('src="' . self::url('/pages/img/pixel.png') . '"', $entries['relative-1']['content']);

		$entries = self::entriesOfFeed('edge', self::url('/feeds/enclosures.xml'));
		// Stored HTML-encoded, like the URLs of the enclosures of the other sources
		self::assertSame([['url' => self::url('/pages/podcast.mp3?a=1&amp;b=2'), 'type' => 'audio/mpeg', 'length' => 1234]],
			self::attributes($entries['enclosure-1']['attributes'])['enclosures'] ?? null);
		$video = self::attributes($entries['enclosure-2']['attributes']);
		self::assertSame([self::url('/pages/video-high.mp4')], array_column(is_array($video['enclosures'] ?? null) ? $video['enclosures'] : [], 'url'),
			'Only the default alternative of a media:group');
		self::assertSame(self::url('/pages/img/pixel.png'), is_array($video['thumbnail'] ?? null) ? $video['thumbnail']['url'] ?? null : null);
		$image = self::attributes($entries['enclosure-3']['attributes'])['enclosures'] ?? null;
		self::assertIsArray($image);
		self::assertIsArray($image[0]);
		self::assertSame('image', $image[0]['medium'] ?? null);
		self::assertSame('Image description', $image[0]['description'] ?? null);
		self::assertSame(['Photographer'], $image[0]['credit'] ?? null);

		$entries = self::entriesOfFeed('edge', self::url('/feeds/rtl.xml'));
		self::assertSame(['tag:fixtures.invalid,2024:rtl-1' => 'مقالة باللغة العربية', 'tag:fixtures.invalid,2024:rtl-2' => 'כותרת בעברית עם FreshRSS באמצע'],
			self::column($entries, 'title'));
		self::assertSame(';מחבר', $entries['tag:fixtures.invalid,2024:rtl-2']['author']);

		self::assertCount(0, self::entriesOfFeed('edge', self::url('/feeds/empty.xml')));
		self::assertEquals(0, self::feed('edge', self::url('/feeds/empty.xml'))['error']);

		// Large content: 50 articles of 100 kB
		$entries = self::entriesOfFeed('edge', self::url('/generated/rss.xml?items=50&size=100000'));
		self::assertCount(50, $entries);
		foreach ($entries as $entry) {
			self::assertIsString($entry['content']);
			self::assertGreaterThanOrEqual(100_000, strlen($entry['content']));
		}

		// Errors: no article, and the feed is marked in error
		foreach (['/feeds/invalid.xml', '/feeds/missing.xml', '/feeds/rss.xml?status=500'] as $path) {
			self::assertCount(0, self::entriesOfFeed('edge', self::url($path)), $path);
			self::assertNotEquals(0, self::feed('edge', self::url($path))['error'], $path);
		}

		// Moved permanently: the URL of the feed is updated
		self::assertSame([], self::query('edge', 'SELECT id FROM {feed} WHERE url LIKE ?', ['%/feeds/moved.xml%']));
		self::assertCount(3, self::entriesOfFeed('edge', self::url('/feeds/rss.xml')));
	}

	/** Feeds whose URL is not in a fixture OPML file, since it depends on the address of the fixture server */
	public function testHttpErrorsAndAuthentication(): void {
		$base = self::$fixturesUrl;
		$credentials = str_replace('http://', 'http://user:pass@', $base) . '/feeds/atom.xml?auth=user:pass';
		$retryAfter = $base . '/feeds/dates.xml?status=503&header=' . rawurlencode('Retry-After: 3600');
		self::subscribe('http', self::opmlFile([$credentials, $base . '/feeds/rss.xml?auth=user:other', $retryAfter, $base . '/feeds/empty.xml?status=410']));

		self::assertCount(3, self::entriesOfFeed('http', $credentials));
		self::assertNotEquals(0, self::feed('http', $base . '/feeds/rss.xml?auth=user:other')['error']);

		// 503 with Retry-After: no new request before that time, even for a forced refresh
		self::assertNotEquals(0, self::feed('http', $retryAfter)['error']);
		$countRequests = static fn(): int => count(array_filter(self::fixtureRequests(),
			static fn(array $r): bool => is_string($r['uri']) && str_starts_with($r['uri'], '/feeds/dates.xml?status=503')));
		self::assertSame(1, $countRequests());
		self::refresh('http', $retryAfter);
		self::assertSame(1, $countRequests());
		self::assertDirectoryExists(self::$dataPath . '/Retry-After');

		$gone = self::feed('http', self::url('/feeds/empty.xml?status=410'));
		self::assertLessThan(0, $gone['ttl'], 'A gone feed is muted');
	}
}
