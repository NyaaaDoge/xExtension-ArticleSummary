<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../phpstan-bootstrap.php';
require_once __DIR__ . '/../lib/ArticleSummaryStore.php';
require_once __DIR__ . '/../lib/ArticleSummaryState.php';

final class ArticleSummaryStateTest extends TestCase
{
    public function testArticleLocksDoNotCollideAndCleanUpAfterReleaseOrCrash(): void
    {
        if (!defined('USERS_PATH')) define('USERS_PATH', __DIR__ . '/../.phpunit.cache/lock-users');
        $directory = USERS_PATH . '/test-user';
        if (!is_dir($directory)) mkdir($directory, 0700, true);
        // IDs 1 and 4 collided in the old 16-stripe implementation.
        $first = \ArticleSummaryState::lockArticle('1');
        $second = null;
        try {
            $second = \ArticleSummaryState::lockArticle('4');
            $this->assertIsResource($second);
            try {
                \ArticleSummaryState::lockArticle('1');
                $this->fail('A duplicate article request was allowed.');
            } catch (\RuntimeException $error) {
                $this->assertSame(409, $error->getCode());
            }
        } finally {
            \ArticleSummaryState::release($first);
            \ArticleSummaryState::release($second);
        }
        $this->assertSame([], glob($directory . '/.articlesummary-request-*.lock'));
        $orphan = $directory . '/.articlesummary-request-orphan.lock';
        touch($orphan);
        $lock = \ArticleSummaryState::lockArticle('1');
        \ArticleSummaryState::release($lock);
        $this->assertFileDoesNotExist($orphan);
        $this->assertSame([], glob($directory . '/.articlesummary-request-*.lock'));
        unlink($directory . '/.articlesummary-requests.lock');
        rmdir($directory);
        rmdir(USERS_PATH);
    }

    public function testFeedAutomationDefaultsAndValidation(): void
    {
        $feed = new \FreshRSS_Feed();
        $this->assertSame(['enabled' => false, 'min_characters' => 0], \ArticleSummaryState::feedSettings($feed));
        $feed->testAttributes[\ArticleSummaryStore::AUTOMATION] = ['enabled' => true, 'min_characters' => 400];
        $this->assertSame(['enabled' => true, 'min_characters' => 400], \ArticleSummaryState::feedSettings($feed));
        $feed->testAttributes[\ArticleSummaryStore::AUTOMATION] = ['enabled' => 'true', 'min_characters' => -5];
        $this->assertSame(['enabled' => false, 'min_characters' => 0], \ArticleSummaryState::feedSettings($feed));
    }

    public function testDailyLimitDefaultsAndPositiveConfiguration(): void
    {
        foreach ([null, '', 0, -1, 'bad'] as $value) $this->assertSame(100, \ArticleSummaryState::dailyLimit($value));
        $this->assertSame(25, \ArticleSummaryState::dailyLimit('25'));
    }

    public function testDayUsesConfiguredTimezone(): void
    {
        $now = new \DateTimeImmutable('2026-12-01 17:00:00 UTC');
        $this->assertSame('2026-12-02', \ArticleSummaryState::day('Asia/Hong_Kong', $now));
        $this->assertSame('2026-12-01', \ArticleSummaryState::day('UTC', $now));
        $this->assertSame($now->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d'), \ArticleSummaryState::day('invalid/timezone', $now));
    }

    public function testQuotaReservesFailuresAndResetsNextDay(): void
    {
        $path = tempnam(__DIR__ . '/../.phpunit.cache', 'quota-');
        try {
            \ArticleSummaryState::reserveAutomaticCall($path, 2, '2026-12-01');
            \ArticleSummaryState::reserveAutomaticCall($path, 2, '2026-12-01');
            try {
                \ArticleSummaryState::reserveAutomaticCall($path, 2, '2026-12-01');
                $this->fail('Exceeded quota was allowed.');
            } catch (\RuntimeException $error) {
                $this->assertSame(429, $error->getCode());
            }
            \ArticleSummaryState::reserveAutomaticCall($path, 2, '2026-12-02');
            $this->assertSame(['day' => '2026-12-02', 'count' => 1], json_decode(file_get_contents($path), true));
            $this->assertLessThan(100, filesize($path));
        } finally {
            unlink($path);
        }
    }

    public function testCorruptQuotaFailsClosed(): void
    {
        $path = tempnam(__DIR__ . '/../.phpunit.cache', 'quota-');
        file_put_contents($path, '{broken');
        try {
            $this->expectException(\RuntimeException::class);
            \ArticleSummaryState::reserveAutomaticCall($path, 100, '2026-12-01');
        } finally {
            unlink($path);
        }
    }

    public function testNonblockingLockRejectsConcurrentRequestsAndReleases(): void
    {
        $path = tempnam(__DIR__ . '/../.phpunit.cache', 'lock-');
        $lock = \ArticleSummaryState::lockFile($path, false);
        try {
            try {
                \ArticleSummaryState::lockFile($path, false);
                $this->fail('Concurrent request acquired the same lock.');
            } catch (\RuntimeException $error) {
                $this->assertSame(409, $error->getCode());
            }
            \ArticleSummaryState::release($lock);
            $lock = \ArticleSummaryState::lockFile($path, false);
            $this->assertIsResource($lock);
        } finally {
            \ArticleSummaryState::release($lock);
            unlink($path);
        }
    }
}
