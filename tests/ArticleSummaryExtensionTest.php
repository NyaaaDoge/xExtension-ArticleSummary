<?php
/**
 * Unit tests for ArticleSummaryExtension
 * ArticleSummaryExtension 单元测试
 */

namespace Tests;

use PHPUnit\Framework\TestCase;

// 加载 bootstrap 文件中的模拟类
require_once __DIR__ . '/../phpstan-bootstrap.php';

// 加载主要的类文件
require_once __DIR__ . '/../extension.php';

class TestArticleSummaryEntry extends \FreshRSS_Entry
{
    private string $id;
    private string $content;

    public function __construct(string $id, string $content)
    {
        $this->id = $id;
        $this->content = $content;
    }

    public function id(): string
    {
        return $this->id;
    }

    public function content(): string
    {
        return $this->content;
    }

    public function _content(string $content): void
    {
        $this->content = $content;
    }
}

class TestArticleSummaryUserConf
{
    public array $attributes = [];
    public int $saveCount = 0;

    public function __get(string $name): mixed
    {
        return $this->attributes[$name] ?? null;
    }

    public function __set(string $name, mixed $value): void
    {
        $this->attributes[$name] = $value;
    }

    public function save(): void
    {
        $this->saveCount++;
    }
}

/**
 * Test class for ArticleSummaryExtension
 * ArticleSummaryExtension 测试类
 */
class ArticleSummaryExtensionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \FreshRSS_Context::$user_conf = null;
        \FreshRSS_Context::$feedList = [];
        \FreshRSS_Factory::$entryDao = null;
        \Minz_Request::$params = [];
        \Minz_Request::$post = false;
    }

    /**
     * Test that the extension class exists
     * 测试扩展类是否存在
     */
    public function testExtensionClassExists(): void
    {
        $this->assertTrue(class_exists('ArticleSummaryExtension'));
    }

    /**
     * Test that the extension extends Minz_Extension
     * 测试扩展是否继承自 Minz_Extension
     */
    public function testExtensionExtendsMinzExtension(): void
    {
        $reflection = new \ReflectionClass('ArticleSummaryExtension');
        $this->assertTrue($reflection->isSubclassOf('Minz_Extension'));
    }

    /**
     * Test that the extension is final
     * 测试扩展是否为 final 类
     */
    public function testExtensionIsFinal(): void
    {
        $reflection = new \ReflectionClass('ArticleSummaryExtension');
        $this->assertTrue($reflection->isFinal());
    }

    /**
     * Test that the init method exists
     * 测试 init 方法是否存在
     */
    public function testInitMethodExists(): void
    {
        $this->assertTrue(method_exists('ArticleSummaryExtension', 'init'));
    }

    /**
     * Test that the addSummaryButton method exists
     * 测试 addSummaryButton 方法是否存在
     */
    public function testAddSummaryButtonMethodExists(): void
    {
        $this->assertTrue(method_exists('ArticleSummaryExtension', 'addSummaryButton'));
    }

    /**
     * Test that the handleConfigureAction method exists
     * 测试 handleConfigureAction 方法是否存在
     */
    public function testHandleConfigureActionMethodExists(): void
    {
        $this->assertTrue(method_exists('ArticleSummaryExtension', 'handleConfigureAction'));
    }

    public function testAddSummaryButtonRendersCenteredHeaderAndVisibleTextCount(): void
    {
        $extension = new \ArticleSummaryExtension();
        $entry = new TestArticleSummaryEntry('entry-1', '<p>Hello <strong>世界</strong>&nbsp;!</p>');

        $result = $extension->addSummaryButton($entry);
        $content = $result->content();

        $this->assertStringContainsString('class="oai-summary-header"', $content);
        $this->assertStringContainsString('class="oai-summary-meta"', $content);
        // Hello + 世界 + ! = 8; spaces/NBSP are not counted
        $this->assertStringContainsString('全文约 8 字', $content);
        $this->assertStringContainsString('阅读约 1 分钟', $content);
        $this->assertStringContainsString('全文约 8 字 · 阅读约 1 分钟', $content);
    }

    public function testZeroWidthCharactersAreNotCounted(): void
    {
        $extension = new \ArticleSummaryExtension();
        // U+200B ZWSP between characters must not count
        $entry = new TestArticleSummaryEntry('entry-zwsp', '<p>测​试</p>');

        $result = $extension->addSummaryButton($entry);

        $this->assertStringContainsString('全文约 2 字 · 阅读约 1 分钟', $result->content());
    }

    public function testReadingTimeRoundsUpAtFourHundredCharacters(): void
    {
        $extension = new \ArticleSummaryExtension();
        $entry = new TestArticleSummaryEntry('entry-401', '<p>' . str_repeat('字', 401) . '</p>');

        $result = $extension->addSummaryButton($entry);

        $this->assertStringContainsString('全文约 401 字 · 阅读约 2 分钟', $result->content());
    }

    public function testReadingTimeUsesConfiguredCharacterSpeed(): void
    {
        $userConf = new TestArticleSummaryUserConf();
        $userConf->oai_reading_speed = 800;
        \FreshRSS_Context::$user_conf = $userConf;
        $extension = new \ArticleSummaryExtension();
        $entry = new TestArticleSummaryEntry('entry-401', '<p>' . str_repeat('字', 401) . '</p>');

        $result = $extension->addSummaryButton($entry);

        $this->assertStringContainsString('阅读约 1 分钟', $result->content());
    }

    public function testInvalidConfiguredCharacterSpeedFallsBackToDefault(): void
    {
        $userConf = new TestArticleSummaryUserConf();
        $userConf->oai_reading_speed = 0;
        \FreshRSS_Context::$user_conf = $userConf;
        $extension = new \ArticleSummaryExtension();
        $entry = new TestArticleSummaryEntry('entry-401', '<p>' . str_repeat('字', 401) . '</p>');

        $result = $extension->addSummaryButton($entry);

        $this->assertStringContainsString('阅读约 2 分钟', $result->content());
    }

    public function testConfigureActionSavesPositiveReadingSpeed(): void
    {
        $userConf = new TestArticleSummaryUserConf();
        \FreshRSS_Context::$user_conf = $userConf;
        \Minz_Request::$post = true;
        \Minz_Request::$params = ['oai_reading_speed' => '800'];

        (new \ArticleSummaryExtension())->handleConfigureAction();

        $this->assertSame(800, $userConf->oai_reading_speed);
        $this->assertSame(1, $userConf->saveCount);
    }

    public function testConfigureActionDefaultsInvalidReadingSpeed(): void
    {
        $userConf = new TestArticleSummaryUserConf();
        \FreshRSS_Context::$user_conf = $userConf;
        \Minz_Request::$post = true;
        \Minz_Request::$params = ['oai_reading_speed' => '0'];

        (new \ArticleSummaryExtension())->handleConfigureAction();

        $this->assertSame(400, $userConf->oai_reading_speed);
    }

    public function testConfigureActionKeepsSavedApiKeyWhenPasswordFieldIsBlank(): void
    {
        $userConf = new TestArticleSummaryUserConf();
        $userConf->oai_key = 'existing-secret';
        \FreshRSS_Context::$user_conf = $userConf;
        \Minz_Request::$post = true;
        \Minz_Request::$params = ['oai_key' => ''];

        (new \ArticleSummaryExtension())->handleConfigureAction();

        $this->assertSame('existing-secret', $userConf->oai_key);
    }

    public function testConfigureActionReplacesApiKeyWhenNewValueIsEntered(): void
    {
        $userConf = new TestArticleSummaryUserConf();
        $userConf->oai_key = 'old-secret';
        \FreshRSS_Context::$user_conf = $userConf;
        \Minz_Request::$post = true;
        \Minz_Request::$params = ['oai_key' => 'new-secret'];

        (new \ArticleSummaryExtension())->handleConfigureAction();

        $this->assertSame('new-secret', $userConf->oai_key);
    }

    public function testConfigureActionSavesProxySettingsAndKeepsBlankPassword(): void
    {
        $userConf = new TestArticleSummaryUserConf();
        $userConf->oai_proxy_password = 'existing-proxy-secret';
        \FreshRSS_Context::$user_conf = $userConf;
        \Minz_Request::$post = true;
        \Minz_Request::$params = [
            'oai_proxy_type' => 'socks5h',
            'oai_proxy_host' => '127.0.0.1',
            'oai_proxy_port' => '1080',
            'oai_proxy_username' => 'proxy-user',
            'oai_proxy_password' => '',
        ];

        (new \ArticleSummaryExtension())->handleConfigureAction();

        $this->assertSame('socks5h', $userConf->oai_proxy_type);
        $this->assertSame('127.0.0.1', $userConf->oai_proxy_host);
        $this->assertSame('1080', $userConf->oai_proxy_port);
        $this->assertSame('proxy-user', $userConf->oai_proxy_username);
        $this->assertSame('existing-proxy-secret', $userConf->oai_proxy_password);
    }

    public function testAddSummaryButtonDoesNotDoubleEscapeRequestUrl(): void
    {
        \Minz_Url::$displayUrl = './?c=ArticleSummary&amp;a=summarize&amp;params%5Bid%5D=entry-1';
        $extension = new \ArticleSummaryExtension();
        $entry = new TestArticleSummaryEntry('entry-1', '<p>Hello</p>');

        $result = $extension->addSummaryButton($entry);
        $content = $result->content();

        $this->assertStringContainsString(
            'data-request="./?c=ArticleSummary&amp;a=summarize&amp;params%5Bid%5D=entry-1"',
            $content
        );
        $this->assertStringNotContainsString('&amp;amp;', $content);
    }

    public function testChineseSummaryButtonLabelIsAiSummary(): void
    {
        $translations = require __DIR__ . '/../i18n/zh-CN/ArticleSummary.php';

        $this->assertSame('AI总结', $translations['button']['summarize']);
    }

    public function testSavedSummaryIsEmbeddedAsEscapedMarkdownWithRegenerationRevision(): void
    {
        $entry = new TestArticleSummaryEntry('1', '<p>Article</p>');
        $summary = '**Saved** </pre><script>alert(1)</script>';
        $entry->_attribute(\ArticleSummaryStore::SUMMARY, $summary);
        $html = (new \ArticleSummaryExtension())->addSummaryButton($entry)->content();
        $this->assertStringContainsString('data-saved="1"', $html);
        $this->assertStringContainsString('data-revision="' . hash('sha256', $summary) . '"', $html);
        $this->assertStringContainsString('&lt;/pre&gt;&lt;script&gt;', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringEndsWith('<p>Article</p>', $html);
    }

    public function testAutomaticEligibilityUsesVisibleCharacterThreshold(): void
    {
        $feed = new \FreshRSS_Feed();
        $feed->testAttributes[\ArticleSummaryStore::AUTOMATION] = ['enabled' => true, 'min_characters' => 3];
        \FreshRSS_Context::$feedList = [1 => $feed];
        $extension = new \ArticleSummaryExtension();
        $this->assertStringContainsString('data-automatic="0"', $extension->addSummaryButton(new TestArticleSummaryEntry('1', '<p>字 字</p>'))->content());
        $this->assertStringContainsString('data-automatic="1"', $extension->addSummaryButton(new TestArticleSummaryEntry('2', '<p>字&nbsp;字 字</p><script>not counted</script>'))->content());
    }

    public function testRssOutputIsUnchanged(): void
    {
        \Minz_Request::$params = ['a' => 'rss'];
        $entry = new TestArticleSummaryEntry('1', '<p>RSS content</p>');
        $entry->_attribute(\ArticleSummaryStore::SUMMARY, 'Private summary');
        $this->assertSame('<p>RSS content</p>', (new \ArticleSummaryExtension())->addSummaryButton($entry)->content());
    }

    public function testFeedUpdatesRetainSavedSummaryAndOtherIncomingAttributes(): void
    {
        $old = new TestArticleSummaryEntry('1', 'Old content');
        $old->_attribute(\ArticleSummaryStore::SUMMARY, 'Saved');
        \FreshRSS_Factory::$entryDao = new class($old) {
            public function __construct(private \FreshRSS_Entry $entry) {}
            public function searchByGuid(int $feed, string $guid): \FreshRSS_Entry { return $this->entry; }
        };
        $updated = new TestArticleSummaryEntry('1', 'Changed content');
        $updated->_attribute('other', 'new value');
        $result = (new \ArticleSummaryExtension())->preserveSummary($updated);
        $this->assertSame('Changed content', $result->content());
        $this->assertSame('Saved', $result->attributeString(\ArticleSummaryStore::SUMMARY));
        $this->assertSame('new value', $result->attributeString('other'));
    }

    public function testDailyLimitConfigurationIsSaved(): void
    {
        $config = new TestArticleSummaryUserConf();
        \FreshRSS_Context::$user_conf = $config;
        \Minz_Request::$post = true;
        \Minz_Request::$params = ['oai_auto_daily_limit' => '12'];
        (new \ArticleSummaryExtension())->handleConfigureAction();
        $this->assertSame(12, $config->oai_auto_daily_limit);
    }
}
