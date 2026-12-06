<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/cli/TodoTracker.php';

use PHPUnit\Framework\Attributes\DataProvider;

final class TodoTrackerTest extends \PHPUnit\Framework\TestCase {
	private string $gitDir = '';

	#[\Override]
	protected function tearDown(): void {
		if ($this->gitDir !== '' && is_dir($this->gitDir)) {
			$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->gitDir, FilesystemIterator::SKIP_DOTS),
				RecursiveIteratorIterator::CHILD_FIRST);
			foreach ($files as $file) {
				assert($file instanceof SplFileInfo);
				$file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
			}
			rmdir($this->gitDir);
		}
	}

	/** @return array<string,array{string,string|null}> */
	public static function provideItems(): array {
		return [
			'line comment' => ["\t\$x = 1;	//TODO: Sanitize  this", 'TODO: Sanitize this'],
			'block comment' => ["<?= _t('a'); /* TODO: move string in JS*/ ?></a>", 'TODO: move string in JS'],
			'HTML comment' => ['<!-- FIXME: broken --> <p>', 'FIXME: broken'],
			'docblock' => ['	 * @todo should be in feedController', 'todo should be in feedController'],
			'hash' => ['# TODO: Add composer install', 'TODO: Add composer install'],
			'lower case' => ['label: labelAverage, // Todo: i18n', 'Todo: i18n'],
			'not a comment' => ["\$todo = 'TODO';", null],
		];
	}

	#[DataProvider('provideItems')]
	public function testItem(string $code, ?string $text): void {
		$item = TodoTracker::item('a.php', 3, $code);
		self::assertSame($text, $item['text'] ?? null);
		if ($item !== null) {
			self::assertSame(trim($code), $item['code']);
			self::assertStringContainsString($item['needle'], $code);
		}
	}

	public function testParseGrep(): void {
		$output = "abc:app/a.php\x0012\x00\t// TODO: one\nabc:Makefile\x003\x00# FIXME: two\n";
		$items = TodoTracker::parseGrep($output, 'abc');
		self::assertSame([['app/a.php', 12, '// TODO: one'], ['Makefile', 3, '# FIXME: two']],
			array_map(static fn(array $item): array => [$item['file'], $item['line'], $item['code']], $items));
	}

	/** @return array{file:string,line:int,code:string,text:string,needle:string} */
	private static function todo(string $file, int $line, string $text): array {
		$item = TodoTracker::item($file, $line, "// TODO: {$text}");
		assert($item !== null);
		return $item;
	}

	public function testMatch(): void {
		$previous = [
			self::todo('a.php', 10, 'same'),
			self::todo('a.php', 20, 'duplicate'),
			self::todo('a.php', 30, 'duplicate'),
			self::todo('a.php', 40, 'moved to another file'),
			self::todo('a.php', 50, 'removed'),
		];
		$current = [
			self::todo('a.php', 2, 'new'),
			self::todo('a.php', 15, 'same'),	// Moved lines
			self::todo('a.php', 35, 'duplicate'),	// One of both removed
			self::todo('b.php', 1, 'moved to another file'),
		];
		['previous' => $matched, 'completed' => $completed] = TodoTracker::match($previous, $current);
		self::assertSame([1 => $previous[0], 2 => $previous[1], 3 => $previous[3]], $matched);
		self::assertSame([$previous[2], $previous[4]], $completed);
	}

	public function testParseBodyHandMade(): void {
		$body = "Intro\n\n<details>\n<summary>Generated with this script</summary>\n\n```php\n<?php\n```\n</details>\n\n" .
			"<!-- ----------------------PASTE HERE---------------------- -->\nResult from " . str_repeat('a', 40) . ":\n---\n\n### Uncompleted (2)\n\n" .
			"* [ ] [app/a.php:12](https://example.net): <code>// TODO: \\'one\\' &lt;b&gt;</code>\n" .
			"* [x] [Makefile:3](https://example.net): <code># TODO: two</code> see #123\n" .
			"\n<!-- ----------------------/PASTE HERE---------------------- -->\nOutro";
		$parsed = TodoTracker::parseBody($body);
		self::assertSame("Intro\n\n", $parsed['before']);
		self::assertSame("\nOutro", $parsed['after']);
		self::assertSame(str_repeat('a', 40), $parsed['commit']);
		self::assertSame(str_repeat('a', 40), $parsed['since']);
		self::assertSame([
			'app/a.php:12' => ['checked' => false, 'note' => ''],
			'Makefile:3' => ['checked' => true, 'note' => ' see #123'],
		], $parsed['marks']);
	}

	public function testParseBodyGenerated(): void {
		$body = "Intro\r\n<!-- freshrss-todo-tracker:start {\"commit\":\"abc\",\"since\":\"def\",\"archived\":2} -->\n_Note_\n\n### Uncompleted (1)\n\n" .
			"* [x] [a.php:1](https://example.net): ``a ` b // TODO: c`` note\n\n### Completed (3)\n\n<details>\n<summary>Removed</summary>\n\n" .
			"* [x] [b.php:2](https://example.net): `// TODO: d` — removed in 123 (#4) on 2026-01-01\n\n</details>\n<!-- freshrss-todo-tracker:end -->\nOutro";
		$parsed = TodoTracker::parseBody($body);
		self::assertSame("Intro\n", $parsed['before']);
		self::assertSame("\nOutro", $parsed['after']);
		self::assertSame(['abc', 'def', 2], [$parsed['commit'], $parsed['since'], $parsed['archived']]);
		self::assertSame(['a.php:1' => ['checked' => true, 'note' => ' note']], $parsed['marks']);
		self::assertSame(['* [x] [b.php:2](https://example.net): `// TODO: d` — removed in 123 (#4) on 2026-01-01'], $parsed['completed']);
	}

	public function testParseBodyWithoutList(): void {
		$parsed = TodoTracker::parseBody('Just an intro');
		self::assertSame('Just an intro', $parsed['before']);
		self::assertNull($parsed['commit']);
	}

	public function testCode(): void {
		self::assertSame('`// TODO: <b>`', TodoTracker::code('// TODO: <b>'));
		self::assertSame('`` a ` b ``', TodoTracker::code('a ` b'));
		self::assertSame(200, mb_strlen(trim(TodoTracker::code(str_repeat('é', 300)), '`')));
	}

	private function git(string ...$args): string {
		$command = ['git', '-C', $this->gitDir, '-c', 'user.name=Test', '-c', 'user.email=test@example.net', '-c', 'commit.gpgsign=false', ...$args];
		exec(implode(' ', array_map('escapeshellarg', $command)) . ' 2>&1', $output, $exitCode);
		self::assertSame(0, $exitCode, implode("\n", $output));
		return trim(implode("\n", $output));
	}

	/** @param array<string,string> $files */
	private function commit(string $message, array $files): string {
		foreach ($files as $file => $content) {
			if (!is_dir(dirname($this->gitDir . '/' . $file))) {
				mkdir(dirname($this->gitDir . '/' . $file), recursive: true);
			}
			file_put_contents($this->gitDir . '/' . $file, $content);
		}
		$this->git('add', '--all');
		$this->git('commit', '--quiet', '--message', $message);
		return $this->git('rev-parse', 'HEAD');
	}

	public function testUpdate(): void {
		exec('git --version', result_code: $exitCode);
		if ($exitCode !== 0) {
			self::markTestSkipped('git is not available');
		}
		$this->gitDir = sys_get_temp_dir() . '/freshrss-todo-tracker-' . bin2hex(random_bytes(4));
		mkdir($this->gitDir);
		$this->git('init', '--quiet');

		$first = $this->commit('First', [
			'app/a.php' => "<?php\n// TODO: kept\n// TODO: removed\n",
			'app/i18n/en/gen.php' => "<?php\n'a' => 'b',	// TODO\n",
			'docs/a.md' => "<!-- TODO: out of scope -->\n",
		]);
		$this->commit('Remove a TODO (#12)', ['app/a.php' => "<?php\n\n// TODO: kept\n// TODO: new\n"]);
		$tracker = new TodoTracker('Owner/Repo', $this->gitDir);

		$update = $tracker->update('Intro', 'HEAD', $first);
		self::assertTrue($update['changed']);
		$body = $update['body'];
		self::assertStringStartsWith("Intro\n\n<!-- freshrss-todo-tracker:start {\"commit\":\"", $body);
		self::assertStringContainsString("### Uncompleted (2)\n\n" .
			'* [ ] [app/a.php:3](https://github.com/Owner/Repo/blob/', $body);
		self::assertStringContainsString("* [ ] [app/a.php:4](", $body);
		self::assertStringContainsString("### Completed (1)\n", $body);
		self::assertMatchesRegularExpression("~\\* \\[x\\] \\[app/a\\.php:3\\]\\(https://github\\.com/Owner/Repo/blob/{$first}/app/a\\.php#L3\\): " .
			'`// TODO: removed` — removed in [0-9a-f]{40} \\(#12\\) on \\d{4}-~', $body);
		self::assertStringContainsString('1 completed since', $update['summary']);

		// Nothing changed
		self::assertFalse($tracker->update($body)['changed']);

		// Check marks and notes are kept when lines move, and the completed items are kept
		$body = str_replace('* [ ] [app/a.php:3]', '* [x] [app/a.php:3]', $body);
		$body = preg_replace('~(\[app/a\.php:4\]\S+ `// TODO: new`)~', '$1 (#34)', $body) ?? '';
		$this->commit('Move lines', ['app/a.php' => "<?php\n\n\n// TODO: kept\n// TODO: new\n"]);
		$update = $tracker->update($body);
		self::assertTrue($update['changed']);
		self::assertStringContainsString('* [x] [app/a.php:4](', $update['body']);
		self::assertMatchesRegularExpression('~\[app/a\.php:5\]\S+ `// TODO: new` \(#34\)\n~', $update['body']);
		self::assertStringContainsString('`// TODO: removed` — removed in', $update['body']);
		self::assertStringContainsString('0 completed since', $update['summary']);

		// The oldest completed items are moved out of the body when it is too long
		$this->commit('Remove all', ['app/a.php' => "<?php\n"]);
		$maxLength = strlen($tracker->update($update['body'])['body']) - 1;
		$update = (new TodoTracker('Owner/Repo', $this->gitDir, $maxLength))->update($update['body']);
		self::assertCount(1, $update['archive']);
		self::assertStringContainsString('`// TODO: removed`', $update['archive'][0]);
		self::assertStringContainsString("### Completed (3)\n", $update['body']);
		self::assertStringContainsString('1 older items were moved to the comments', $update['body']);
		self::assertLessThanOrEqual($maxLength, strlen($update['body']));
	}
}
