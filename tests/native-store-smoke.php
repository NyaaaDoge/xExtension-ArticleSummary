<?php
// Optional compatibility check against an unmodified FreshRSS 1.31.0 source checkout.
// php -d extension=pdo_sqlite tests/native-store-smoke.php /path/to/FreshRSS
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = $argv[1] ?? '';
if (!is_file($root . '/lib/Minz/ModelPdo.php')) {
    fwrite(STDERR, "Provide the path to a FreshRSS 1.31.0 checkout.\n");
    exit(1);
}
// Cache invalidation and UTF-8/ASCII helpers are stubbed; persistence and DAOs are native.
function invalidateHttpCache(string $username = ''): bool { return true; }
function safe_utf8(?string $text): string { return $text ?? ''; }
function safe_ascii(?string $text): string { return $text ?? ''; }
if (!function_exists('mb_strcut')) {
    function mb_strcut(string $text, int $start, ?int $length = null, string $encoding = 'UTF-8'): string { return substr($text, $start, $length); }
}
foreach (['lib/Minz/Pdo.php', 'lib/Minz/PdoSqlite.php', 'lib/Minz/ModelPdo.php', 'app/Models/AttributesTrait.php',
    'app/Models/EntryDAO.php', 'app/Models/EntryDAOSQLite.php', 'app/Models/FeedDAO.php'] as $file) {
    require_once $root . '/' . $file;
}
require_once __DIR__ . '/../lib/ArticleSummaryStore.php';

$checks = 0;
$check = static function (bool $value) use (&$checks): void {
    if (!$value) throw new RuntimeException('Native compatibility assertion failed: ' . ($checks + 1));
    $checks++;
};
$pdo = new Minz_PdoSqlite('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->setPrefix('native_');
$pdo->exec('CREATE TABLE `_entry` (id TEXT PRIMARY KEY, guid TEXT, title TEXT, author TEXT, content TEXT, link TEXT,
    date INTEGER, lastSeen INTEGER, lastModified INTEGER, lastUserModified INTEGER, hash BLOB,
    is_read INTEGER, is_favorite INTEGER, id_feed INTEGER, tags TEXT, attributes TEXT)');
$pdo->exec('CREATE TABLE `_feed` (id INTEGER PRIMARY KEY, attributes TEXT)');
$pdo->exec("INSERT INTO `_entry` (id,guid,id_feed,attributes,is_read,is_favorite,content)
    VALUES ('100', 'guid-100', 1, '{\"thumbnail\":{\"url\":\"image.png\"}}', 1, 1, 'Article')");
$pdo->exec("INSERT INTO `_feed` VALUES (1, '{\"feed_digest\":true}')");
$store = new ArticleSummaryStore('native-test-user', $pdo);
$staleFeed = json_decode($pdo->query('SELECT attributes FROM `_feed`')->fetchColumn(), true);
$check($store->saveSummary('100', '**持久化**'));
$row = $pdo->query('SELECT * FROM `_entry`')->fetch(PDO::FETCH_ASSOC);
$model = new class { use FreshRSS_AttributesTrait; };
$model->_attributes($row['attributes']);
$check($model->attributeString(ArticleSummaryStore::SUMMARY) === '**持久化**');
$check($model->attributeArray('thumbnail') === ['url' => 'image.png']);
$check($row['content'] === 'Article' && $row['is_read'] === 1 && $row['is_favorite'] === 1);
$staleEntry = json_decode($row['attributes'], true);
$check($store->saveFeedSettings(1, ['enabled' => true, 'min_characters' => 400]));
$settings = json_decode($pdo->query('SELECT attributes FROM `_feed`')->fetchColumn(), true);
$check($settings['feed_digest'] === true && $settings[ArticleSummaryStore::AUTOMATION]['min_characters'] === 400);
$check($store->saveSummary('100', 'Replacement'));
$nativeFeed = new FreshRSS_FeedDAO('native-test-user', $pdo);
$nativeEntry = new FreshRSS_EntryDAOSQLite('native-test-user', $pdo);
$check($nativeFeed->updateFeed(1, ['attributes' => $staleFeed + ['SimplePieHash' => 'updated']]));
$check($nativeEntry->updateEntry(['id' => '100', 'guid' => 'guid-100', 'title' => 'Updated', 'author' => '',
    'content' => 'Updated article', 'link' => 'https://example.test/', 'date' => 1700000000, 'lastSeen' => 1700000000,
    'hash' => str_repeat('a', 32), 'is_read' => null, 'is_favorite' => null, 'id_feed' => 1, 'tags' => '', 'attributes' => $staleEntry]));
$row = $pdo->query('SELECT * FROM `_entry`')->fetch(PDO::FETCH_ASSOC);
$check(json_decode($row['attributes'], true)[ArticleSummaryStore::SUMMARY] === 'Replacement');
$check(!array_key_exists('articlesummary_write', json_decode($row['attributes'], true)));
$check($row['content'] === 'Updated article' && $row['is_read'] === 1 && $row['is_favorite'] === 1);
$settings = json_decode($pdo->query('SELECT attributes FROM `_feed`')->fetchColumn(), true);
$check($settings['SimplePieHash'] === 'updated' && $settings[ArticleSummaryStore::AUTOMATION]['enabled'] === true);
$check((int)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='trigger'")->fetchColumn() === 2);
$pdo->exec("DELETE FROM `_entry` WHERE id = '100'");
$check(!$store->saveSummary('100', 'Late result'));
echo "Native FreshRSS PDO/SQLite/attributes compatibility: {$checks} checks passed.\n";
