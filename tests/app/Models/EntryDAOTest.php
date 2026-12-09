<?php
declare(strict_types=1);

final class EntryDAOTest extends \PHPUnit\Framework\TestCase {

	#[\Override]
	protected function tearDown(): void {
		FreshRSS_Context::initSystem(reload: true);
		FreshRSS_Context::systemConf()->_attribute('simplepie_syslog_enabled', false);
	}

	private static function setMaxContentSize(int $maxSize): void {
		$limits = FreshRSS_Context::systemConf()->limits;
		$limits['max_article_content_size'] = $maxSize;
		FreshRSS_Context::systemConf()->limits = $limits;
	}

	public function test_limitContentSize_keepsShorterContent(): void {
		self::setMaxContentSize(100);
		$content = '<p>' . str_repeat('a', 93) . '</p>';
		self::assertSame($content, FreshRSS_EntryDAO::limitContentSize($content));
		self::setMaxContentSize(0);
		$content = str_repeat('<p>a</p>', 1000);
		self::assertSame($content, FreshRSS_EntryDAO::limitContentSize($content));
	}

	public function test_limitContentSize_truncatesToWellFormedHtml(): void {
		self::setMaxContentSize(100);
		$content = '<p>' . str_repeat('a', 30) . '</p><p><img src="https://example.net/' . str_repeat('x', 100) . '" alt="a<b">b</p>';
		$truncated = FreshRSS_EntryDAO::limitContentSize($content);
		self::assertLessThanOrEqual(100, strlen($truncated));
		self::assertSame('<p>' . str_repeat('a', 30) . '</p><p></p>', $truncated);
	}

	public function test_limitContentSize_doesNotLeaveAnAttributeOpen(): void {
		self::setMaxContentSize(60);
		$content = '<p>text</p><img alt="a<b' . str_repeat('c', 100) . '">';
		$truncated = FreshRSS_EntryDAO::limitContentSize($content);
		self::assertLessThanOrEqual(60, strlen($truncated));
		self::assertStringStartsWith('<p>text</p>', $truncated);
		self::assertStringNotContainsString('<img', $truncated);
	}
}
