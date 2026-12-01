<?php
/**
 * PHPStan bootstrap file
 * PHPStan 启动文件
 */

// Define constants for FreshRSS if not already defined
if (!defined('FRESHRSS_PATH')) {
    define('FRESHRSS_PATH', __DIR__ . '/../../..');
}

// Define XML constants if not already defined
if (!defined('XML_ELEMENT_NODE')) {
    define('XML_ELEMENT_NODE', 1);
}

if (!defined('XML_TEXT_NODE')) {
    define('XML_TEXT_NODE', 3);
}

// Mock FreshRSS classes for static analysis
if (!class_exists('FreshRSS_Context')) {
    class FreshRSS_Context {
        public static $user_conf;
        public static array $feedList = [];
        public static function feeds(): array { return self::$feedList; }
    }
}

if (!class_exists('FreshRSS_Entry')) {
    class FreshRSS_Entry {
        private array $testAttributes = [];
        public function attributeString(string $name): ?string { return $this->testAttributes[$name] ?? null; }
        public function _attribute(string $name, mixed $value): void { $this->testAttributes[$name] = $value; }
        public function feedId(): int { return 1; }
        public function guid(): string { return 'guid'; }
        public function feed(): ?FreshRSS_Feed { return FreshRSS_Context::$feedList[$this->feedId()] ?? null; }
        public function id(): string {
            return '';
        }
        public function title(): string {
            return '';
        }
        public function author(): string {
            return '';
        }
        public function content(): string {
            return '';
        }
        public function _content(string $content): void {
        }
    }
}

if (!class_exists('FreshRSS_Factory')) {
    class FreshRSS_Factory {
        public static mixed $entryDao = null;
        public static mixed $feedDao = null;
        public static function createEntryDao() {
            return self::$entryDao;
        }
        public static function createFeedDao() { return self::$feedDao; }
    }
}

if (!class_exists('FreshRSS_Feed')) {
    class FreshRSS_Feed {
        public array $testAttributes = [];
        public function attributeArray(string $name): ?array { return $this->testAttributes[$name] ?? null; }
    }
}

if (!class_exists('Minz_ModelPdo')) {
    class Minz_ModelPdo {
        public static ?PDO $testPdo = null;
        protected PDO $pdo;
        public function __construct(?PDO $pdo = null) {
            $this->pdo = $pdo ?? self::$testPdo;
        }
    }
}

if (!class_exists('Minz_User')) {
    class Minz_User {
        public static function name(): ?string { return 'test-user'; }
    }
}

if (!class_exists('Minz_Log')) {
    class Minz_Log {
        public static array $errors = [];
        public static function error(string $message): void {
            self::$errors[] = $message;
            $path = getenv('ARTICLE_SUMMARY_TEST_LOG');
            if (is_string($path) && $path !== '') file_put_contents($path, $message . PHP_EOL, FILE_APPEND | LOCK_EX);
        }
    }
}

if (!class_exists('Minz_Extension')) {
    class Minz_Extension {
        protected array $csp_policies = [];
        
        public function init(): void {
        }
        
        public function registerHook(string $hook, callable $callback): void {
        }
        
        public function registerController(string $name): void {
        }
        
        public function registerTranslates(string $path): void {
        }
        
        public function getFileUrl(string $file, string $type): string {
            return '';
        }
        
        public function handleConfigureAction(): void {
        }
    }
}

if (!class_exists('Minz_ActionController')) {
    class Minz_ActionController {
        public $view;
        
        public function __construct() {
            $this->view = new Minz_View();
        }
    }
}

if (!class_exists('Minz_Request')) {
    class Minz_Request {
        public static array $params = [];
        public static bool $post = false;

        public static function param(string $name, $default = null) {
            return self::$params[$name] ?? $default;
        }
        
        public static function isPost(): bool {
            return self::$post;
        }
    }
}

if (!class_exists('FreshRSS_Auth')) {
    class FreshRSS_Auth {
        public static string $testToken = '';
        public static bool $testAccess = true;
        public static function hasAccess(): bool { return self::$testAccess; }
        public static function csrfToken(): string {
            return self::$testToken;
        }
    }
}

if (!class_exists('Minz_Url')) {
    class Minz_Url {
        public static string $displayUrl = '';

        public static function display(array $params): string {
            return self::$displayUrl;
        }
    }
}

if (!class_exists('Minz_View')) {
    class Minz_View {
        public function _layout(?string $layout): void {}
        public static function appendStyle(string $url): void {
        }
        
        public static function appendScript(string $url): void {
        }
    }
}

if (!class_exists('Minz_HookType')) {
    class Minz_HookType {
        public const EntryBeforeDisplay = 'entry_before_display';
    }
}

if (!class_exists('DOMNode')) {
    class DOMNode {
        public int $nodeType;
        public string $nodeName;
        public string $nodeValue;
        public iterable $childNodes;
        public ?DOMNode $firstChild;
        
        public function getAttribute(string $name): string {
            return '';
        }
        
        public function hasChildNodes(): bool {
            return false;
        }
        
        public function getFirstChild(): ?DOMNode {
            return null;
        }
    }
}

if (!class_exists('DOMDocument')) {
    class DOMDocument {
        public function loadHTML(string $html): bool {
            return true;
        }
    }
}

if (!class_exists('DOMXPath')) {
    class DOMXPath {
        public function __construct() {
        }
        
        public function query(string $expression): DOMNodeList {
            return new DOMNodeList();
        }
    }
}

if (!class_exists('DOMNodeList')) {
    class DOMNodeList implements IteratorAggregate {
        public function getIterator(): Traversable {
            return new ArrayIterator([]);
        }
    }
}

if (!function_exists('_t')) {
    function _t(string $key, ...$args): string {
        return $key;
    }
}
