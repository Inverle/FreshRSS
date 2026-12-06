<?php
declare(strict_types=1);

/**
 * Keeps the list of the TODO and FIXME comments of the source code in the body of a GitHub issue,
 * with the ones removed from the code since the list was started. See `cli/todo-tracker.php`.
 *
 * The state is the commit of the last update, in a hidden comment of the body: the previous list is collected again from that commit,
 * and compared with the current one. An item is identified by its file and its comment text (from TODO/FIXME), not by its line number,
 * so moving code doesn't complete it, and an item with the same text in another file is considered moved (e.g. a renamed file).
 *
 * @phpstan-type TodoItem array{file:string,line:int,code:string,text:string,needle:string}
 * @phpstan-type TodoMark array{checked:bool,note:string}
 * @phpstan-type TodoBody array{before:string,after:string,commit:?string,since:?string,archived:int,marks:array<string,TodoMark>,completed:list<string>}
 */
final class TodoTracker {
	/** Same comment markers as the list that was made by hand in https://github.com/FreshRSS/FreshRSS/issues/7923 (case-insensitive) */
	public const PATTERN = '(//|/\*|\* @|#|<!--)[[:space:]]?(TODO|FIXME)';
	public const PATHSPECS = [
		'app', 'cli', 'lib', 'p', 'Makefile', ':(glob)*.php', ':(glob)*.neon',
		':!app/i18n', ':!cli/i18n',	// Translations and their tools, which mark untranslated texts with a TODO comment
		':!lib/marienfressinaud', ':!lib/phpgt', ':!lib/phpmailer', ':!lib/simplepie', ':!p/scripts/vendor',	// Third-party libraries
	];
	/** GitHub’s limit for the body of an issue */
	public const MAX_BODY_LENGTH = 65536;
	private const MAX_CODE_LENGTH = 200;
	private const START = '<!-- freshrss-todo-tracker:start ';
	private const END = '<!-- freshrss-todo-tracker:end -->';

	public function __construct(private readonly string $repo, private readonly string $gitDir, private readonly int $maxBodyLength = self::MAX_BODY_LENGTH) {
	}

	/**
	 * @param list<string> $args
	 * @throws RuntimeException
	 */
	private function git(array $args, bool $allowNoMatch = false): string {
		$process = proc_open(['git', '-C', $this->gitDir, ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		if ($process === false) {
			throw new RuntimeException('Cannot run git');
		}
		$output = stream_get_contents($pipes[1]) ?: '';
		$error = stream_get_contents($pipes[2]) ?: '';
		fclose($pipes[1]);
		fclose($pipes[2]);
		$exitCode = proc_close($process);
		if ($exitCode !== 0 && !($allowNoMatch && $exitCode === 1 && $error === '')) {
			throw new RuntimeException('git ' . implode(' ', $args) . ' failed: ' . trim($error));
		}
		return $output;
	}

	/** @throws RuntimeException */
	public function commit(string $rev): string {
		return trim($this->git(['rev-parse', '--verify', '--end-of-options', $rev . '^{commit}']));
	}

	/**
	 * @return list<TodoItem>
	 * @throws RuntimeException
	 */
	public function collect(string $commit): array {
		$output = $this->git(['grep', '-I', '-n', '-i', '-E', '-z', '-e', self::PATTERN, $commit, '--', ...self::PATHSPECS], allowNoMatch: true);
		return self::parseGrep($output, $commit);
	}

	/**
	 * @param string $output Output of `git grep -n -z <pattern> <commit>`: `<commit>:<file>\0<line>\0<code>` per line
	 * @return list<TodoItem>
	 */
	public static function parseGrep(string $output, string $commit): array {
		$items = [];
		foreach (explode("\n", $output) as $record) {
			$fields = explode("\0", $record, 3);
			if (count($fields) === 3 && str_starts_with($fields[0], $commit . ':')) {
				$item = self::item(substr($fields[0], strlen($commit) + 1), (int)$fields[1], $fields[2]);
				if ($item !== null) {
					$items[] = $item;
				}
			}
		}
		return $items;
	}

	/** @return TodoItem|null */
	public static function item(string $file, int $line, string $code): ?array {
		if (!preg_match('~' . str_replace('[[:space:]]', '\s', self::PATTERN) . '~i', $code, $matches, PREG_OFFSET_CAPTURE)) {
			return null;
		}
		$needle = rtrim(substr($code, $matches[0][1]));	// The comment, for `git log -S`
		$text = substr($code, $matches[2][1]);	// From TODO/FIXME to the end of the comment
		$text = (preg_split('~\*/|-->~', $text, 2) ?: [$text])[0];
		$text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
		return ['file' => $file, 'line' => $line, 'code' => trim($code), 'text' => $text, 'needle' => $needle];
	}

	/**
	 * Pairs the current items with the previous ones: same file and text first (in the order of the lines, for duplicates),
	 * then same text in another file (moved).
	 * @param list<TodoItem> $previous
	 * @param list<TodoItem> $current
	 * @return array{previous:array<int,TodoItem>,completed:list<TodoItem>} The previous item of each current item (by index), and the previous items that are gone
	 */
	public static function match(array $previous, array $current): array {
		$matched = [];
		$remaining = array_keys($previous);
		foreach ([true, false] as $sameFile) {
			$byKey = [];
			foreach ($remaining as $i) {
				$byKey[($sameFile ? $previous[$i]['file'] : '') . "\0" . $previous[$i]['text']][] = $i;
			}
			foreach ($current as $j => $item) {
				$key = ($sameFile ? $item['file'] : '') . "\0" . $item['text'];
				$candidates = $byKey[$key] ?? [];
				if (!isset($matched[$j]) && $candidates !== []) {
					$matched[$j] = $previous[array_shift($candidates)];
					$byKey[$key] = $candidates;
				}
			}
			$remaining = $byKey === [] ? [] : array_merge(...array_values($byKey));
			sort($remaining);
		}
		return ['previous' => $matched, 'completed' => array_values(array_map(static fn(int $i): array => $previous[$i], $remaining))];
	}

	/**
	 * @param string $anchor Text that the region must contain: the region starts at the last `$start` before it
	 * @return array{0:int,1:int}|null Offsets of the start of `$start` and of the end of the first `$end` after it
	 */
	private static function region(string $text, string $start, string $end, string $anchor = ''): ?array {
		$anchorPosition = $anchor === '' ? strpos($text, $start) : strpos($text, $anchor);
		$from = $anchorPosition === false ? false : strrpos(substr($text, 0, $anchorPosition + strlen($start)), $start);
		$to = $from === false || $anchorPosition === false ? false : strpos($text, $end, $anchorPosition + strlen($anchor));
		return $from === false || $to === false ? null : [$from, $to + strlen($end)];
	}

	/**
	 * Splits an issue body into the text around the generated list, its state, the marks of the uncompleted items, and the completed items.
	 * Also reads the list that was made by hand (between `PASTE HERE` comments, with `Result from <commit>`), and then drops the script it was made with.
	 * @return TodoBody
	 */
	public static function parseBody(string $body): array {
		$body = str_replace("\r\n", "\n", $body);
		$result = ['before' => $body, 'after' => '', 'commit' => null, 'since' => null, 'archived' => 0, 'marks' => [], 'completed' => []];
		// No regular expressions over the whole body: FreshRSS lowers `pcre.backtrack_limit`
		if (($region = self::region($body, self::START, self::END)) !== null) {
			$inner = substr($body, $region[0] + strlen(self::START), $region[1] - $region[0] - strlen(self::START) - strlen(self::END));
			[$json, $inner] = explode(' -->', $inner, 2) + ['', ''];
			$state = json_decode($json, associative: true);
			if (is_array($state)) {
				$result['commit'] = is_string($state['commit'] ?? null) ? $state['commit'] : null;
				$result['since'] = is_string($state['since'] ?? null) ? $state['since'] : $result['commit'];
				$result['archived'] = is_int($state['archived'] ?? null) ? $state['archived'] : 0;
			}
		} elseif (($region = self::region($body, '<!--', '/PASTE HERE', 'PASTE HERE')) !== null && ($end = strpos($body, '-->', $region[1])) !== false) {
			// The list that was made by hand
			$region[1] = $end + strlen('-->');
			$inner = substr($body, $region[0], $region[1] - $region[0]);
			if (preg_match('/Result from ([0-9a-f]{40})/', $inner, $commit)) {
				$result['commit'] = $result['since'] = $commit[1];
			}
		} else {
			return $result;
		}
		$result['before'] = substr($body, 0, $region[0]);
		$result['after'] = substr($body, $region[1]);
		// The script that the list was made by hand with, replaced by the link to this one
		if (($script = self::region($result['before'], '<details>', '</details>', '<summary>Generated with this script</summary>')) !== null) {
			$result['before'] = substr($result['before'], 0, $script[0]) . ltrim(substr($result['before'], $script[1]));
		}

		$section = '';
		foreach (explode("\n", $inner) as $line) {
			if (preg_match('/^#+ (Uncompleted|Completed)/', $line, $heading)) {
				$section = $heading[1];
			} elseif ($section === 'Completed' && preg_match('/^[*-] /', $line)) {
				$result['completed'][] = $line;
			} elseif ($section === 'Uncompleted' &&
				preg_match('/^[*-] \[([ xX])\] \[([^\]\n]+:\d+)\]\([^)\s]*\): (?:<code>.*?<\/code>|(`+).*?(?<!`)\3(?!`))(.*)$/', $line, $item)) {
				$result['marks'][$item[2]] = ['checked' => $item[1] !== ' ', 'note' => $item[4]];
			}
		}
		return $result;
	}

	/** Markdown code span of a line of code, shortened if too long */
	public static function code(string $code): string {
		if (mb_strlen($code, 'UTF-8') > self::MAX_CODE_LENGTH) {
			$code = rtrim(mb_substr($code, 0, self::MAX_CODE_LENGTH - 1, 'UTF-8')) . '…';
		}
		preg_match_all('/`+/', $code, $runs);
		$fence = str_repeat('`', max([0, ...array_map('strlen', $runs[0])]) + 1);
		$padding = str_contains($code, '`') ? ' ' : '';
		return $fence . $padding . $code . $padding . $fence;
	}

	/** @param TodoItem $item */
	private function itemLink(array $item, string $commit): string {
		return "[{$item['file']}:{$item['line']}](https://github.com/{$this->repo}/blob/{$commit}/{$item['file']}#L{$item['line']}): " . self::code($item['code']);
	}

	/**
	 * The commit that removed an item: the most recent one that changed the number of occurrences of its comment in its file
	 * @param TodoItem $item
	 * @return array{commit:string,date:string,pr:?string}|null
	 * @throws RuntimeException
	 */
	public function removal(array $item, string $from, string $to): ?array {
		$log = trim($this->git(['log', '-n', '1', '--format=%H%x00%cs%x00%s', '-S' . $item['needle'], "{$from}..{$to}", '--', $item['file']]));
		$fields = explode("\0", $log, 3);
		if (count($fields) !== 3) {
			return null;
		}
		$pr = preg_match('/\(#(\d+)\)$|^Merge pull request #(\d+)/', $fields[2], $matches) ? ($matches[1] ?: $matches[2] ?? null) : null;
		return ['commit' => $fields[0], 'date' => $fields[1], 'pr' => $pr];
	}

	/**
	 * Computes the new body of the issue
	 * @param string|null $since Previous commit, when the body doesn't have a list yet
	 * @return array{body:string,changed:bool,archive:list<string>,summary:string}
	 * @throws RuntimeException
	 */
	public function update(string $body, string $rev = 'HEAD', ?string $since = null): array {
		$parsed = self::parseBody($body);
		$commit = $this->commit($rev);
		$previousCommit = $parsed['commit'] ?? ($since === null ? null : $this->commit($since));
		$previous = $previousCommit === null ? [] : $this->collect($previousCommit);
		$current = $this->collect($commit);
		['previous' => $matched, 'completed' => $gone] = self::match($previous, $current);

		$unchanged = $previousCommit !== null && str_contains($body, self::START) && $gone === [] && count($matched) === count($current);
		foreach ($current as $j => $item) {
			$unchanged = $unchanged && isset($matched[$j]) && $matched[$j]['file'] === $item['file'] && $matched[$j]['line'] === $item['line'];
		}
		if ($unchanged) {
			return ['body' => $body, 'changed' => false, 'archive' => [],
				'summary' => 'No change in the list of ' . count($current) . " TODO items since {$previousCommit}.\n"];
		}

		$open = [];
		foreach ($current as $j => $item) {
			$mark = isset($matched[$j]) ? ($parsed['marks']["{$matched[$j]['file']}:{$matched[$j]['line']}"] ?? null) : null;
			$open[] = '* [' . (($mark['checked'] ?? false) ? 'x' : ' ') . '] ' . $this->itemLink($item, $commit) . ($mark['note'] ?? '');
		}

		$completed = [];
		foreach ($gone as $item) {
			assert($previousCommit !== null);
			$removal = $this->removal($item, $previousCommit, $commit);
			$note = $parsed['marks']["{$item['file']}:{$item['line']}"]['note'] ?? '';
			$completed[] = [
				'date' => $removal['date'] ?? '',
				'line' => '* [x] ' . $this->itemLink($item, $previousCommit) . $note . ' — ' . ($removal === null ? 'removed' :
					"removed in {$removal['commit']}" . ($removal['pr'] === null ? '' : " (#{$removal['pr']})") . " on {$removal['date']}"),
			];
		}
		usort($completed, static fn(array $a, array $b): int => strcmp($b['date'], $a['date']));	// Most recent first
		$completed = [...array_column($completed, 'line'), ...$parsed['completed']];

		$since = $parsed['since'] ?? $previousCommit ?? $commit;
		$before = rtrim($parsed['before']);
		$archive = [];
		while (true) {
			$archived = $parsed['archived'] + count($archive);
			$block = self::START . json_encode(['commit' => $commit, 'since' => $since, 'archived' => $archived], JSON_UNESCAPED_SLASHES) . " -->\n" .
				"_Updated automatically from {$commit} by [`cli/todo-tracker.php`](https://github.com/{$this->repo}/blob/{$commit}/cli/todo-tracker.php). " .
				"Check marks and notes after an uncompleted item are kept, other changes to the list are overwritten._\n\n" .
				'### Uncompleted (' . count($open) . ")\n\n" . implode("\n", $open) . "\n\n" .
				'### Completed (' . (count($completed) + $archived) . ")\n\n" .
				"<details>\n<summary>Removed from the code since {$since}</summary>\n\n" .
				($completed === [] ? '' : implode("\n", $completed) . "\n\n") .
				($archived === 0 ? '' : "{$archived} older items were moved to the comments of this issue (size limit of the issue).\n\n") .
				"</details>\n" . self::END;
			$newBody = ($before === '' ? '' : $before . "\n\n") . $block . $parsed['after'];
			if (strlen($newBody) <= $this->maxBodyLength) {
				break;
			}
			if ($completed === []) {
				throw new RuntimeException('The body of the issue is too long: ' . strlen($newBody) . ' > ' . $this->maxBodyLength);
			}
			array_unshift($archive, array_pop($completed));	// The oldest completed item
		}

		$summary = count($open) . ' uncompleted (' . (count($current) - count($matched)) . ' new), ' . count($gone) .
			' completed since ' . ($previousCommit ?? '(none)') . ', ' . (count($completed) + $archived) . " completed in total.\n" .
			($gone === [] ? '' : "\n" . implode("\n", array_slice($completed, 0, count($gone))) . "\n") .
			($archive === [] ? '' : "\n" . count($archive) . " completed items moved out of the body because of its size limit.\n");
		return ['body' => $newBody, 'changed' => trim($newBody) !== trim($body), 'archive' => $archive, 'summary' => $summary];
	}
}
