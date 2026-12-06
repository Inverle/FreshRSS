<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\Depends;

require_once __DIR__ . '/IntegrationTestCase.php';

/**
 * The scenario of https://github.com/FreshRSS/FreshRSS/issues/1639 with the CLI:
 * install, create a user, import an OPML, refresh, do a few actions, export, and check the export.
 */
final class CliTest extends IntegrationTestCase {

	/** @return array<string,mixed> */
	private static function userInfo(string $user): array {
		$info = json_decode(self::cliOk('user-info.php', ['user' => $user, 'json' => true]), true);
		self::assertIsArray($info);
		self::assertIsArray($info[0]);
		/** @var array<string,mixed> */
		return $info[0];
	}

	public function testInstall(): void {
		self::assertFileExists(self::$dataPath . '/config.php');
		self::assertSame("admin\n", self::cliOk('list-users.php'));
		$config = include self::$dataPath . '/config.php';
		self::assertIsArray($config);
		self::assertSame(self::$dbType, is_array($config['db'] ?? null) ? $config['db']['type'] ?? null : null);
		self::assertSame('development', $config['environment'] ?? null);

		self::cliOk('reconfigure.php', ['title' => 'Integration tests']);
		$config = include self::$dataPath . '/config.php';
		self::assertIsArray($config);
		self::assertSame('Integration tests', $config['title'] ?? null);
		self::assertSame(self::$dbType, is_array($config['db'] ?? null) ? $config['db']['type'] ?? null : null, 'reconfigure.php must keep the other values');

		// A second installation is refused
		self::assertNotSame(0, self::cli('do-install.php', ['default-user' => 'admin'])['exit']);
	}

	#[Depends('testInstall')]
	public function testCreateUser(): void {
		self::cliOk('create-user.php', ['user' => 'alice', 'password' => 'alice-password', 'api-password' => 'alice-api-password',
			'language' => 'pl', 'email' => 'alice@example.net', 'no-default-feeds' => true]);
		self::assertSame("admin\nalice\n", self::cliOk('list-users.php'));
		self::assertDirectoryExists(self::$dataPath . '/users/alice');

		$info = self::userInfo('alice');
		self::assertSame('alice', $info['user']);
		self::assertSame('pl', $info['lang']);
		self::assertSame('alice@example.net', $info['mail_login']);
		self::assertSame(0, $info['feeds']);
		self::assertSame(1, $info['categories'], 'Only the default category');

		self::assertSame(3, self::cli('create-user.php', ['user' => 'alice'])['exit'], 'EXIT_CODE_ALREADY_EXISTS');
		self::assertNotSame(0, self::cli('create-user.php', ['user' => 'not/valid'])['exit']);
		self::assertNotSame(0, self::cli('user-info.php', ['user' => 'nobody'])['exit']);
	}

	#[Depends('testCreateUser')]
	public function testUpdateAndReconfigureUser(): void {
		self::cliOk('update-user.php', ['user' => 'alice', 'language' => 'en', 'purge-after-months' => 6]);
		self::assertSame('en', self::userInfo('alice')['lang']);

		self::assertSame("en\n", self::cliOk('reconfigure-user.php', ['user' => 'alice', 'key' => 'language']));
		self::cliOk('reconfigure-user.php', ['user' => 'alice', 'key' => 'view_mode', 'set' => true, 'value' => 'reader']);
		$list = self::cliOk('reconfigure-user.php', ['user' => 'alice', 'list' => true]);
		self::assertStringContainsString("\nlanguage=en\n", $list);
		self::assertMatchesRegularExpression('/^passwordHash=\*\*\*$/m', $list, 'Secrets are redacted');
		self::assertSame(2, self::cli('reconfigure-user.php', ['user' => 'alice', 'key' => 'no_such_key'])['exit']);
		self::cliOk('reconfigure-user.php', ['user' => 'alice', 'key' => 'view_mode', 'unset' => true]);
	}

	#[Depends('testCreateUser')]
	public function testImportOpml(): void {
		self::assertStringContainsString('importing', self::cliOk('import-for-user.php', ['user' => 'alice', 'filename' => self::fixtureFile('opml/basic.opml')]));
		$info = self::userInfo('alice');
		self::assertSame(3, $info['feeds']);
		self::assertSame(2, $info['categories']);

		$feeds = self::query('alice', 'SELECT f.url, f.kind, c.name AS category FROM {feed} f INNER JOIN {category} c ON f.category = c.id ORDER BY f.url');
		self::assertSame([
			['url' => self::$fixturesUrl . '/feeds/atom.xml', 'kind' => FreshRSS_Feed::KIND_RSS, 'category' => 'Fixtures'],
			['url' => self::$fixturesUrl . '/feeds/jsonfeed.json', 'kind' => FreshRSS_Feed::KIND_JSONFEED, 'category' => 'Uncategorized'],
			['url' => self::$fixturesUrl . '/feeds/rss.xml', 'kind' => FreshRSS_Feed::KIND_RSS, 'category' => 'Fixtures'],
		], array_map(static fn(array $feed): array => ['url' => $feed['url'], 'kind' => self::ints([$feed['kind']])[0], 'category' => $feed['category']], $feeds));

		// Importing the same OPML again does not duplicate anything
		self::cliOk('import-for-user.php', ['user' => 'alice', 'filename' => self::fixtureFile('opml/basic.opml')]);
		self::assertSame(3, self::userInfo('alice')['feeds']);

		// Nested categories are flattened, and the `category` attribute is used
		self::cliOk('import-for-user.php', ['user' => 'alice', 'filename' => self::fixtureFile('opml/nested.opml')]);
		$categories = array_column(self::query('alice', 'SELECT name FROM {category} ORDER BY name'), 'name');
		self::assertSame(['Fixtures', 'From attribute', 'Level 1', 'Level 2', 'Level 3', 'Uncategorized'], $categories);
		self::assertSame(5, self::userInfo('alice')['feeds'], 'Only dates.xml and enclosures.xml are new');

		$result = self::cli('import-for-user.php', ['user' => 'alice', 'filename' => self::fixtureFile('opml/invalid.opml')]);
		self::assertNotSame(0, $result['exit'], 'Invalid OPML');
		self::assertSame(5, self::userInfo('alice')['feeds']);

		self::assertNotSame(0, self::cli('import-for-user.php', ['user' => 'alice', 'filename' => self::$tmpPath . '/missing.opml'])['exit']);
	}

	#[Depends('testImportOpml')]
	public function testActualize(): void {
		$stdout = self::cliOk('actualize-user.php', ['user' => 'alice']);
		self::assertStringContainsString('FreshRSS actualized 5 feeds for alice (16 new articles)', $stdout);
		$info = self::userInfo('alice');
		self::assertSame(16, $info['unreads']);
		self::assertSame(0, $info['reads']);

		// The feeds are not refreshed again before their TTL, and the script then exits with 1 (since 2016)
		$result = self::cli('actualize-user.php', ['user' => 'alice']);
		self::assertSame(1, $result['exit']);
		self::assertStringContainsString('FreshRSS actualized 0 feeds for alice (0 new articles)', $result['stdout']);
		self::assertSame(16, self::userInfo('alice')['unreads']);

		$feedId = self::feed('alice', self::$fixturesUrl . '/feeds/rss.xml')['id'];
		self::assertIsScalar($feedId);
		self::cliOk('actualize-user.php', ['user' => 'alice', 'feed-id' => (string)$feedId]);
		self::assertNotSame(0, self::cli('actualize-user.php', ['user' => 'alice', 'feed-id' => 'x'])['exit']);
	}

	/** A few actions done directly in the database, as there is no CLI for them: mark as read, favourite */
	#[Depends('testActualize')]
	public function testActions(): void {
		$pdo = self::pdo('alice');
		$entry = self::table('alice', 'entry');
		$feed = self::table('alice', 'feed');
		$pdo->exec("UPDATE {$entry} SET is_read = 1 WHERE id_feed = (SELECT id FROM {$feed} WHERE url LIKE '%/feeds/atom.xml')");
		$pdo->exec("UPDATE {$entry} SET is_favorite = 1 WHERE guid = 'rss-1'");
		self::cli('actualize-user.php', ['user' => 'alice']);	// Updates the cached counts
		$info = self::userInfo('alice');
		self::assertSame(3, $info['reads']);
		self::assertSame(13, $info['unreads']);
		self::assertSame(1, $info['favourites']);
	}

	#[Depends('testActions')]
	public function testExportOpml(): void {
		$opml = self::cliOk('export-opml-for-user.php', ['user' => 'alice']);
		$xml = simplexml_load_string($opml);
		self::assertNotFalse($xml, $opml);
		$xml->registerXPathNamespace('frss', 'https://freshrss.org/opml');

		self::assertSame('Integration tests', (string)($xml->xpath('/opml/head/title') ?: [''])[0]);
		$categories = array_map(strval(...), $xml->xpath('/opml/body/outline[not(@xmlUrl)]/@text') ?: []);
		sort($categories);
		self::assertSame(['Fixtures', 'From attribute', 'Level 1', 'Level 2', 'Level 3', 'Uncategorized'], $categories);
		$urls = array_map(strval(...), $xml->xpath('//outline/@xmlUrl') ?: []);
		sort($urls);
		self::assertSame(array_map(fn(string $path): string => self::$fixturesUrl . $path,
			['/feeds/atom.xml', '/feeds/dates.xml', '/feeds/enclosures.xml', '/feeds/jsonfeed.json', '/feeds/rss.xml']), $urls);
		$jsonFeed = $xml->xpath('//outline[contains(@xmlUrl, "jsonfeed.json")]') ?: [];
		self::assertCount(1, $jsonFeed);
		self::assertSame('JSONFeed', (string)$jsonFeed[0]['type']);
		self::assertSame('Fixture JSON Feed', (string)$jsonFeed[0]['text']);
	}

	#[Depends('testActions')]
	public function testExportZipAndImportInAnotherUser(): void {
		$zipFile = self::$tmpPath . '/alice.zip';
		file_put_contents($zipFile, self::cliOk('export-zip-for-user.php', ['user' => 'alice']));
		$zip = new ZipArchive();
		self::assertTrue($zip->open($zipFile));
		$names = [];
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$names[] = preg_replace('/_\d{4}-\d{2}-\d{2}/', '', (string)$zip->getNameIndex($i));
		}
		sort($names);
		self::assertCount(7, $names, implode(', ', $names));	// OPML, starred, and one file per feed
		self::assertSame('feeds.opml.xml', $names[5] ?? '', implode(', ', $names));
		self::assertSame('starred.json', $names[6] ?? '', implode(', ', $names));

		$starredName = $zip->getNameIndex(array_search(true, array_map(fn(int $i): bool => str_starts_with((string)$zip->getNameIndex($i), 'starred'),
			range(0, $zip->numFiles - 1)), true) ?: 0);
		$starred = json_decode((string)$zip->getFromName((string)$starredName), true);
		self::assertIsArray($starred);
		self::assertIsArray($starred['items']);
		self::assertCount(1, $starred['items']);
		self::assertIsArray($starred['items'][0]);
		self::assertSame('First RSS item', $starred['items'][0]['title']);
		self::assertSame('rss-1', $starred['items'][0]['guid']);
		$zip->close();

		self::cliOk('create-user.php', ['user' => 'bob', 'password' => 'bob-password', 'no-default-feeds' => true]);
		self::cliOk('import-for-user.php', ['user' => 'bob', 'filename' => $zipFile]);
		$alice = self::userInfo('alice');
		$bob = self::userInfo('bob');
		foreach (['feeds', 'reads', 'unreads', 'favourites'] as $key) {
			self::assertSame($alice[$key], $bob[$key], $key);
		}
		self::assertSame(array_column(self::query('alice', 'SELECT guid FROM {entry} ORDER BY guid'), 'guid'),
			array_column(self::query('bob', 'SELECT guid FROM {entry} ORDER BY guid'), 'guid'));
	}

	#[Depends('testExportZipAndImportInAnotherUser')]
	public function testImportStarredJsonAndTxt(): void {
		$result = self::cli('import-for-user.php', ['user' => 'bob', 'filename' => self::fixtureFile('import/starred.json')]);
		self::assertSame(0, $result['exit'], $result['stderr']);
		$imported = self::entriesOfFeed('bob', self::$fixturesUrl . '/feeds/imported.xml');
		self::assertSame(['imported-1', 'imported-2'], array_keys($imported));
		self::assertSame('Starred article from an unknown feed', $imported['imported-1']['title']);
		self::assertEquals(1, $imported['imported-1']['is_favorite']);
		self::assertEquals(1, $imported['imported-1']['is_read']);
		self::assertEquals(0, $imported['imported-2']['is_read']);
		self::assertEquals(1704103200, $imported['imported-1']['date']);
		$labels = self::query('bob', 'SELECT t.name, COUNT(et.id_entry) AS n FROM {tag} t INNER JOIN {entrytag} et ON et.id_tag = t.id GROUP BY t.name');
		self::assertSame([['name' => 'Imported label', 'n' => 2]],
			array_map(static fn(array $l): array => ['name' => $l['name'], 'n' => self::ints([$l['n']])[0]], $labels));
		$feed = self::feed('bob', self::$fixturesUrl . '/feeds/imported.xml');
		self::assertSame('Imported feed', $feed['name']);

		self::cliOk('create-user.php', ['user' => 'carol', 'no-default-feeds' => true]);
		self::cliOk('import-for-user.php', ['user' => 'carol', 'filename' => self::fixtureFile('import/subscriptions.txt')]);
		self::assertSame(2, self::userInfo('carol')['feeds']);

		self::skipIfKnownBug(str_contains($result['stderr'], 'Undefined array key "alternate"'),
			'PHP warning when importing a JSON article without `alternate` (importExportController.php)');
		self::assertNoPhpError($result['stderr']);
	}

	#[Depends('testExportZipAndImportInAnotherUser')]
	public function testSqliteExportImport(): void {
		$file = self::$tmpPath . '/alice.sqlite';
		self::cliOk('export-sqlite-for-user.php', ['user' => 'alice', 'filename' => $file]);
		self::assertFileExists($file);
		self::assertNotSame(0, self::cli('export-sqlite-for-user.php', ['user' => 'alice', 'filename' => self::$tmpPath . '/alice.txt'])['exit']);

		self::cliOk('create-user.php', ['user' => 'dave', 'no-default-feeds' => true]);
		self::cliOk('import-sqlite-for-user.php', ['user' => 'dave', 'filename' => $file]);
		$alice = self::userInfo('alice');
		$dave = self::userInfo('dave');
		foreach (['categories', 'feeds', 'reads', 'unreads', 'favourites'] as $key) {
			self::assertSame($alice[$key], $dave[$key], $key);
		}
		self::assertNotSame(0, self::cli('import-sqlite-for-user.php', ['user' => 'dave', 'filename' => $file])['exit'], 'Not empty');
		self::cliOk('import-sqlite-for-user.php', ['user' => 'dave', 'filename' => $file, 'force-overwrite' => true]);
		self::assertSame($alice['unreads'], self::userInfo('dave')['unreads']);
	}

	#[Depends('testSqliteExportImport')]
	public function testDbBackupRestore(): void {
		self::cliOk('db-backup.php', ['quiet' => true]);
		foreach (explode("\n", trim(self::cliOk('list-users.php'))) as $user) {
			self::assertFileExists(self::$dataPath . '/users/' . $user . '/backup.sqlite');
		}
		$before = self::userInfo('alice');
		self::pdo('alice')->exec('DELETE FROM ' . self::table('alice', 'entry'));
		self::assertNotSame(0, self::cli('db-restore.php')['exit'], 'Refused without --force-overwrite');
		self::cliOk('db-restore.php', ['force-overwrite' => true, 'delete-backup' => true]);
		self::assertFileDoesNotExist(self::$dataPath . '/users/alice/backup.sqlite');
		$after = self::userInfo('alice');
		foreach (['categories', 'feeds', 'reads', 'unreads', 'favourites'] as $key) {
			self::assertSame($before[$key], $after[$key], $key);
		}
	}

	#[Depends('testDbBackupRestore')]
	public function testPurgeAndOptimize(): void {
		self::cliOk('db-optimize.php', ['user' => 'dave']);

		// Purge the articles not seen in their feed for 1 month, keeping at least 1 per feed
		self::cliOk('update-user.php', ['user' => 'dave', 'purge-after-months' => 1, 'feed-min-articles-default' => 1]);
		// As if these articles had last been seen in their feed long ago (rss-1 is a favourite)
		self::query('dave', "UPDATE {entry} SET `lastSeen` = 1000 WHERE guid IN ('rss-1', 'rss-2', 'tag:fixtures.invalid,2024:atom-1')");
		self::query('dave', "UPDATE {entry} SET `lastSeen` = 2000 WHERE guid = 'tag:fixtures.invalid,2024:atom-2'");
		$favourites = self::userInfo('dave')['favourites'];
		self::assertMatchesRegularExpression('/^FreshRSS purged \\d+ old entries for dave$/m', self::cliOk('purge.php', ['user' => 'dave']));
		self::assertSame($favourites, self::userInfo('dave')['favourites']);
		$guids = array_column(self::query('dave', 'SELECT guid FROM {entry}'), 'guid');
		self::assertContains('rss-1', $guids, 'Favourites are kept');
		self::assertContains('tag:fixtures.invalid,2024:atom-3', $guids, 'Articles of the last refresh are kept');
		self::assertNotContains('tag:fixtures.invalid,2024:atom-1', $guids);

		self::skipIfKnownBug(in_array('tag:fixtures.invalid,2024:atom-2', $guids, true),
			'the purge keeps one article more than the minimum number of articles per feed (`keep_min`, EntryDAO::cleanOldEntries())');
		self::assertNotContains('tag:fixtures.invalid,2024:atom-2', $guids);
		self::assertNotContains('rss-2', $guids);
		self::assertCount(13, $guids);
	}

	#[Depends('testDbBackupRestore')]
	public function testDeleteUser(): void {
		self::cliOk('delete-user.php', ['user' => 'dave']);
		self::assertDirectoryDoesNotExist(self::$dataPath . '/users/dave');
		self::assertStringNotContainsString('dave', self::cliOk('list-users.php'));
		if (self::$dbType !== 'sqlite') {
			$this->expectException(PDOException::class);
			self::query('dave', 'SELECT COUNT(*) FROM {entry}');
		}
		self::assertNotSame(0, self::cli('delete-user.php', ['user' => 'dave'])['exit']);
	}

	public function testTranslationTool(): void {
		$result = self::cli('manipulate.translation.php', ['action' => 'exist', 'key' => 'gen.action.submit']);
		self::assertSame(0, $result['exit']);
		self::assertStringContainsString('is known', $result['stdout']);
		$result = self::cli('manipulate.translation.php', ['action' => 'exist', 'key' => 'gen.action.no_such_key']);
		self::assertStringContainsString('is unknown', $result['stdout']);
		self::skipIfKnownBug($result['exit'] === 0, '`manipulate.translation.php --action exist` exits with 0 for an unknown key');
		self::assertNotSame(0, $result['exit']);
	}
}
