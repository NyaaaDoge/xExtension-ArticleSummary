<?php

namespace Tests;

use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../phpstan-bootstrap.php';
require_once __DIR__ . '/../lib/ArticleSummaryStore.php';

final class RacingSummaryPdo extends PDO
{
    public bool $race = true;

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        if ($this->race && str_starts_with($query, 'UPDATE `_entry`')) {
            $this->race = false;
            $this->exec("UPDATE _entry SET attributes = '{\"other_extension\":\"concurrent value\"}', is_read = 0 WHERE id = '1'");
        }
        return parent::prepare($query, $options);
    }
}

final class ArticleSummaryStoreTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) $this->markTestSkipped('Enable pdo_sqlite.');
        $this->pdo = new PDO('sqlite::memory:');
        $this->schema($this->pdo);
    }

    private function schema(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE _entry (id TEXT PRIMARY KEY, attributes TEXT, content TEXT, is_read INTEGER, is_favorite INTEGER)');
        $pdo->exec('CREATE TABLE _feed (id INTEGER PRIMARY KEY, attributes TEXT, name TEXT)');
        $pdo->exec("INSERT INTO _entry VALUES ('1', '{\"other_extension\":\"original\"}', 'Original content', 1, 1)");
        $pdo->exec("INSERT INTO _feed VALUES (1, '{\"digest\":true}', 'Original feed')");
    }

    public function testSummaryOnlyUpdatesAttributesAndReplacesWithoutHistory(): void
    {
        $store = new \ArticleSummaryStore($this->pdo);
        $this->assertTrue($store->saveSummary('1', '**First**'));
        $this->assertTrue($store->saveSummary('1', '**Second**'));
        $row = $this->pdo->query('SELECT * FROM _entry')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('Original content', $row['content']);
        $this->assertEquals(1, $row['is_read']);
        $this->assertEquals(1, $row['is_favorite']);
        $this->assertSame(['other_extension' => 'original', \ArticleSummaryStore::SUMMARY => '**Second**'], json_decode($row['attributes'], true));
    }

    public function testCasRetriesAndPreservesConcurrentChanges(): void
    {
        $pdo = new RacingSummaryPdo('sqlite::memory:');
        $this->schema($pdo);
        $this->assertTrue((new \ArticleSummaryStore($pdo))->saveSummary('1', 'Summary'));
        $row = $pdo->query('SELECT * FROM _entry')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['other_extension' => 'concurrent value', \ArticleSummaryStore::SUMMARY => 'Summary'], json_decode($row['attributes'], true));
        $this->assertEquals(0, $row['is_read']);
    }

    public function testFeedSettingsPreserveDigestAndNativeFields(): void
    {
        $settings = ['enabled' => true, 'min_characters' => 400];
        $this->assertTrue((new \ArticleSummaryStore($this->pdo))->saveFeedSettings(1, $settings));
        $row = $this->pdo->query('SELECT * FROM _feed')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('Original feed', $row['name']);
        $this->assertSame(['digest' => true, \ArticleSummaryStore::AUTOMATION => $settings], json_decode($row['attributes'], true));
    }

    public function testDeletedArticlesCannotBeRecreatedByLateGeneration(): void
    {
        $store = new \ArticleSummaryStore($this->pdo);
        $this->assertTrue($store->saveSummary('1', 'Summary'));
        $this->pdo->exec("DELETE FROM _entry WHERE id = '1'");
        $this->assertFalse($store->saveSummary('1', 'Late summary'));
        $this->assertEquals(0, $this->pdo->query('SELECT COUNT(*) FROM _entry')->fetchColumn());
    }

    public function testNativeRefreshSnapshotsCannotRemoveOrRollBackSavedAttributes(): void
    {
        // Cover both SQLite defaults and deployments which enable recursive triggers.
        foreach ([0, 1] as $recursive) {
            $this->pdo->exec('PRAGMA recursive_triggers=' . $recursive);
            $store = new \ArticleSummaryStore($this->pdo);
            $oldEntry = $this->pdo->query('SELECT attributes FROM _entry')->fetchColumn();
            $oldFeed = $this->pdo->query('SELECT attributes FROM _feed')->fetchColumn();
            $this->assertTrue($store->saveSummary('1', 'First'));
            $this->assertTrue($store->saveFeedSettings(1, ['enabled' => true, 'min_characters' => 400]));
            $firstEntry = $this->pdo->query('SELECT attributes FROM _entry')->fetchColumn();
            $firstFeed = $this->pdo->query('SELECT attributes FROM _feed')->fetchColumn();
            $this->assertTrue($store->saveSummary('1', 'Latest'));
            $settings = ['enabled' => false, 'min_characters' => 500];
            $this->assertTrue($store->saveFeedSettings(1, $settings));
            foreach ([[$oldEntry, $oldFeed], [$firstEntry, $firstFeed]] as [$entry, $feed]) {
                $entryAttributes = json_decode($entry, true);
                $entryAttributes['native'] = 'updated';
                $update = $this->pdo->prepare('UPDATE _entry SET attributes=?, content=? WHERE id=?');
                $update->execute([json_encode($entryAttributes), 'Updated article', '1']);
                $update = $this->pdo->prepare('UPDATE _feed SET attributes=? WHERE id=?');
                $update->execute([$feed, 1]);
                $saved = json_decode($this->pdo->query('SELECT attributes FROM _entry')->fetchColumn(), true);
                $this->assertSame('Latest', $saved[\ArticleSummaryStore::SUMMARY]);
                $this->assertSame('updated', $saved['native']);
                $this->assertArrayNotHasKey('articlesummary_write', $saved);
                $saved = json_decode($this->pdo->query('SELECT attributes FROM _feed')->fetchColumn(), true);
                $this->assertSame($settings, $saved[\ArticleSummaryStore::AUTOMATION]);
                $this->assertArrayNotHasKey('articlesummary_write', $saved);
            }
            $this->assertSame('Updated article', $this->pdo->query('SELECT content FROM _entry')->fetchColumn());
            $this->assertEquals(2, $this->pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='trigger'")->fetchColumn());
        }
    }

    public function testEmptyNativeSnapshotsPreserveSummaryAndFeedSettings(): void
    {
        $store = new \ArticleSummaryStore($this->pdo);
        $settings = ['enabled' => true, 'min_characters' => 400];
        $this->assertTrue($store->saveSummary('1', 'Saved summary'));
        $this->assertTrue($store->saveFeedSettings(1, $settings));
        foreach ([0, 1] as $recursive) {
            $this->pdo->exec('PRAGMA recursive_triggers=' . $recursive);
            foreach ([null, '', '[]', '{}', '{broken'] as $snapshot) {
                foreach (['_entry', '_feed'] as $table) {
                    $update = $this->pdo->prepare('UPDATE ' . $table . ' SET attributes=? WHERE id=?');
                    $update->execute([$snapshot, '1']);
                }
                $entry = json_decode($this->pdo->query('SELECT attributes FROM _entry')->fetchColumn(), true);
                $feed = json_decode($this->pdo->query('SELECT attributes FROM _feed')->fetchColumn(), true);
                $this->assertSame([\ArticleSummaryStore::SUMMARY => 'Saved summary'], $entry);
                $this->assertSame([\ArticleSummaryStore::AUTOMATION => $settings], $feed);
            }
        }
    }

    public function testNullAttributesWorkButMalformedAttributesAreNotOverwritten(): void
    {
        $store = new \ArticleSummaryStore($this->pdo);
        $this->pdo->exec('UPDATE _entry SET attributes = NULL');
        $this->assertTrue($store->saveSummary('1', 'Summary'));
        $this->pdo->exec("INSERT INTO _entry (id, attributes) VALUES ('2', '{broken')");
        $this->assertFalse($store->saveSummary('2', 'New summary'));
        $this->assertSame('{broken', $this->pdo->query("SELECT attributes FROM _entry WHERE id='2'")->fetchColumn());
    }
}
