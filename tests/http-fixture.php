<?php
// Local integration fixture only. Never initialize a database when served by a real web server.
$stateFile = getenv('ARTICLE_SUMMARY_TEST_STATE');
if (PHP_SAPI !== 'cli-server' || !is_string($stateFile) || $stateFile === '') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../phpstan-bootstrap.php';
require_once __DIR__ . '/../extension.php';
require_once __DIR__ . '/../Controllers/ArticleSummaryController.php';

define('USERS_PATH', dirname($stateFile) . '/users');
if (!is_dir(USERS_PATH . '/test-user')) mkdir(USERS_PATH . '/test-user', 0700, true);
$pdo = new PDO('sqlite:' . $stateFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA busy_timeout=3000');
$pdo->exec('CREATE TABLE IF NOT EXISTS _entry (id TEXT PRIMARY KEY, attributes TEXT, content TEXT, is_read INTEGER, is_favorite INTEGER)');
$pdo->exec('CREATE TABLE IF NOT EXISTS _feed (id INTEGER PRIMARY KEY, attributes TEXT, name TEXT)');
if (!$pdo->query('SELECT COUNT(*) FROM _feed')->fetchColumn()) {
    $pdo->exec("INSERT INTO _feed VALUES (1, '{\"digest\":true}', 'Test feed')");
}
for ($id = 1; $id <= 20; $id++) {
    // Only initialize once; subsequent requests must leave deleted articles deleted.
    if (!is_file(dirname($stateFile) . '/initialized')) {
        $statement = $pdo->prepare('INSERT OR IGNORE INTO _entry VALUES (?, ?, ?, 1, 1)');
        $statement->execute([(string) $id, '{"other_extension":"original"}', '<p>Article body 字字字</p>']);
    }
}
touch(dirname($stateFile) . '/initialized');
Minz_ModelPdo::$testPdo = $pdo;
Minz_Request::$params = array_merge($_GET, $_POST);
Minz_Request::$post = $_SERVER['REQUEST_METHOD'] === 'POST';
FreshRSS_Auth::$testToken = 'fixture-csrf';
FreshRSS_Auth::$testAccess = ($_GET['anonymous'] ?? '') !== '1';

final class HttpFixtureEntry extends FreshRSS_Entry
{
    public function __construct(private array $row)
    {
        foreach (json_decode($row['attributes'] ?? '{}', true) as $key => $value) $this->_attribute($key, $value);
    }
    public function id(): string { return $this->row['id']; }
    public function content(): string { return $this->row['content']; }
    public function _content(string $content): void { $this->row['content'] = $content; }
    public function title(): string { return 'Test title'; }
    public function author(): string { return 'Test author'; }
}

FreshRSS_Factory::$entryDao = new class($pdo) {
    public function __construct(private PDO $pdo) {}
    public function searchById(string $id): ?FreshRSS_Entry {
        $statement = $this->pdo->prepare('SELECT * FROM _entry WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? new HttpFixtureEntry($row) : null;
    }
};
FreshRSS_Factory::$feedDao = new class($pdo) {
    public function __construct(private PDO $pdo) {}
    public function searchById(int $id): ?FreshRSS_Feed {
        $statement = $this->pdo->prepare('SELECT * FROM _feed WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) return null;
        $feed = new FreshRSS_Feed();
        $feed->testAttributes = json_decode($row['attributes'], true);
        return $feed;
    }
};
FreshRSS_Context::$feedList = [1 => FreshRSS_Factory::$feedDao->searchById(1)];
FreshRSS_Context::$user_conf = (object) [
    'oai_provider' => 'openai', 'oai_url' => getenv('ARTICLE_SUMMARY_TEST_PROVIDER'),
    'oai_key' => 'fixture-key', 'oai_model' => 'fixture-model', 'oai_prompt' => 'Summarize.',
    'oai_proxy_type' => 'direct', 'oai_auto_daily_limit' => 2, 'timezone' => 'Asia/Hong_Kong',
];

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/health') { echo 'ready'; return; }
if ($path === '/state') {
    header('Content-Type: application/json');
    echo json_encode([
        'entries' => $pdo->query('SELECT * FROM _entry')->fetchAll(PDO::FETCH_ASSOC),
        'feed' => $pdo->query('SELECT * FROM _feed')->fetch(PDO::FETCH_ASSOC),
        'usage' => is_file(USERS_PATH . '/test-user/.articlesummary-usage.json')
            ? json_decode(file_get_contents(USERS_PATH . '/test-user/.articlesummary-usage.json'), true) : null,
        'errors' => is_file((string) getenv('ARTICLE_SUMMARY_TEST_LOG'))
            ? file((string) getenv('ARTICLE_SUMMARY_TEST_LOG'), FILE_IGNORE_NEW_LINES) : [],
    ]);
    return;
}
if ($path === '/delete' && Minz_Request::isPost()) {
    $statement = $pdo->prepare('DELETE FROM _entry WHERE id = ?');
    $statement->execute([$_POST['id']]);
    echo 'deleted';
    return;
}
if ($path === '/render') {
    $entry = FreshRSS_Factory::$entryDao->searchById($_GET['id'] ?? '1');
    if ($entry === null) { http_response_code(404); return; }
    Minz_Url::$displayUrl = '/?a=summarize&id=' . $entry->id();
    echo (new ArticleSummaryExtension())->addSummaryButton($entry)->content();
    return;
}
$action = $_GET['a'] ?? '';
$controller = new FreshExtension_ArticleSummary_Controller();
if ($action === 'summarize') $controller->summarizeAction();
elseif ($action === 'feedSettings') $controller->feedSettingsAction();
elseif ($action === 'testConnection') $controller->testConnectionAction();
else http_response_code(404);
