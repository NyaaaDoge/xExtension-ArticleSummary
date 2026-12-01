<?php
/**
 * ArticleSummaryExtension - FreshRSS extension for AI article summarization
 * ArticleSummaryExtension - 用于AI文章总结的FreshRSS插件
 */
require_once __DIR__ . '/lib/ArticleSummaryStore.php';
require_once __DIR__ . '/lib/ArticleSummaryState.php';

final class ArticleSummaryExtension extends Minz_Extension
{
  public const READING_SPEED_DEFAULT = 400;
  private ?array $displayFeeds = null;

  /**
   * Content Security Policy settings
   * 内容安全策略设置
   */
  protected array $csp_policies = [
    'default-src' => '*',
  ];

  /**
   * Initialize the extension
   * 初始化插件
   */
  #[\Override]
  public function init(): void
  {
    // Register hook to add summary button to each article
    // 注册钩子，为每篇文章添加总结按钮
    // 使用字符串方式以兼容旧版本 FreshRSS
    $this->registerHook('entry_before_display', [$this, 'addSummaryButton']);
    $this->registerHook('entry_before_update', [$this, 'preserveSummary']);
    $this->registerHook('js_vars', [$this, 'javascriptVariables']);

    // Register controller for handling summarization requests
    // 注册控制器以处理总结请求
    $this->registerController('ArticleSummary');

    // Register translations
    // 注册翻译文件
    $this->registerTranslates(__DIR__ . '/i18n');

    // Only set default prompt if not already set (null)
    // 仅当提示词尚未设置时（null）才设置默认值
    if (is_null(FreshRSS_Context::$user_conf->oai_prompt)) {
      FreshRSS_Context::$user_conf->oai_prompt = _t('ArticleSummary.config.default_prompt');
      FreshRSS_Context::$user_conf->save();
    }

    // Append static resources
    // 附加静态资源
    Minz_View::appendStyle($this->getFileUrl('style.css', 'css'));
    Minz_View::appendScript($this->getFileUrl('marked.js', 'js'));
    Minz_View::appendScript($this->getFileUrl('script.js', 'js'));
  }

  /**
   * Add summary button to article content
   * 向文章内容添加总结按钮
   *
   * @param FreshRSS_Entry $entry The article entry
   * @return FreshRSS_Entry Modified article entry with summary button
   */
  public function addSummaryButton(FreshRSS_Entry $entry): FreshRSS_Entry
  {
    // Check if current request is for RSS feed
    // 检查当前请求是否为RSS feed
    if (Minz_Request::param('a') === 'rss') {
      return $entry; // Return original entry without modifying it for RSS
    }

    // Generate URL for summarization request
    // 生成总结请求的URL
    $url_summary = Minz_Url::display(array(
      'c' => 'ArticleSummary',
      'a' => 'summarize',
      'params' => array(
        'id' => $entry->id()
      )
    ));

    $entryContent = $entry->content();
    $wordCount = self::countVisibleCharacters($entryContent);
    $summary = $entry->attributeString(ArticleSummaryStore::SUMMARY) ?? '';
    // Reuse the preloaded feed collection; no extra query for every article in a timeline.
    $this->displayFeeds ??= FreshRSS_Context::feeds();
    $settings = ArticleSummaryState::feedSettings($this->displayFeeds[$entry->feedId()] ?? null);
    $automatic = $settings['enabled'] && $wordCount >= $settings['min_characters'];
    $wordCountText = $this->formatWordCount($wordCount) . ' · ' . $this->formatReadingTime($wordCount);
    $requestUrl = html_entity_decode($url_summary, ENT_QUOTES | ENT_HTML5, 'UTF-8');

    // Get translated texts
    // 获取翻译文本
    $summarizeText = _t('ArticleSummary.button.summarize');
    $loadingText = _t('ArticleSummary.status.loading');
    $errorText = _t('ArticleSummary.status.error');
    $requestFailedText = _t('ArticleSummary.status.request_failed');

    // Add summary button and container to article content with translated texts as data attributes
    // 向文章内容添加总结按钮和容器，并将翻译文本作为data属性
    $entry->_content(
      '<div class="oai-summary-wrap" data-automatic="' . ($automatic ? '1' : '0') . '" data-saved="' . ($summary !== '' ? '1' : '0') . '" data-revision="' . ($summary === '' ? '' : hash('sha256', $summary)) . '">'
      . '<div class="oai-summary-header">'
      . '<button data-request="' . htmlspecialchars($requestUrl, ENT_QUOTES, 'UTF-8') . '" '
      . 'data-summarize-text="' . htmlspecialchars($summarizeText, ENT_QUOTES, 'UTF-8') . '" '
      . 'data-regenerate-text="' . htmlspecialchars(_t('ArticleSummary.button.regenerate'), ENT_QUOTES, 'UTF-8') . '" '
      . 'data-loading-text="' . htmlspecialchars($loadingText, ENT_QUOTES, 'UTF-8') . '" '
      . 'data-error-text="' . htmlspecialchars($errorText, ENT_QUOTES, 'UTF-8') . '" '
      . 'data-request-failed-text="' . htmlspecialchars($requestFailedText, ENT_QUOTES, 'UTF-8') . '" '
      . 'class="btn btn-important oai-summary-btn">' . htmlspecialchars($summary !== '' ? _t('ArticleSummary.button.regenerate') : $summarizeText, ENT_QUOTES, 'UTF-8') . '</button>'
      . '<span class="oai-summary-meta">' . htmlspecialchars($wordCountText, ENT_QUOTES, 'UTF-8') . '</span>'
      . '</div>'
      . '<p class="oai-summary-status" role="status" aria-live="polite"></p>'
      . '<div class="oai-summary-content">' . ($summary === '' ? '' : '<pre class="oai-summary-source">' . htmlspecialchars($summary, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>') . '</div>'
      . '</div>'
      . $entryContent
    );

    return $entry;
  }

  public static function countVisibleCharacters(string $content): int
  {
    $text = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', '', $content);
    if (!is_string($text)) {
      $text = $content;
    }

    $text = strip_tags($text);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    // Drop ASCII/Unicode spaces (incl. NBSP, U+3000) and format chars (ZWSP, BOM, soft hyphen)
    $normalizedText = preg_replace('/[\s\p{Z}\p{Cf}]+/u', '', trim($text));
    if (is_string($normalizedText)) {
      $text = $normalizedText;
    }

    if (function_exists('mb_strlen')) {
      return mb_strlen($text, 'UTF-8');
    }

    if (preg_match_all('/./us', $text, $matches) === false) {
      return strlen($text);
    }

    return count($matches[0]);
  }

  private function formatWordCount(int $wordCount): string
  {
    return sprintf($this->metaTemplate('ArticleSummary.meta.word_count', '全文约 %s 字'), number_format($wordCount));
  }

  private function readingSpeed(): int
  {
    $readingSpeed = filter_var(
      FreshRSS_Context::$user_conf->oai_reading_speed ?? null,
      FILTER_VALIDATE_INT
    );
    if (!is_int($readingSpeed) || $readingSpeed < 1) {
      return self::READING_SPEED_DEFAULT;
    }
    return $readingSpeed;
  }

  private function formatReadingTime(int $wordCount): string
  {
    $minutes = max(1, (int)ceil($wordCount / $this->readingSpeed()));
    return sprintf($this->metaTemplate('ArticleSummary.meta.reading_time', '阅读约 %s 分钟'), $minutes);
  }

  private function metaTemplate(string $key, string $fallback): string
  {
    $template = _t($key);
    if ($template === $key || $template === '') {
      return $fallback;
    }
    return $template;
  }

  /**
   * Handle configuration action
   * 处理配置动作
   */
  public function handleConfigureAction(): void {
    if (Minz_Request::isPost()) {
      // Get form inputs
      // 获取表单输入
      $oai_url = Minz_Request::param('oai_url', '');
      $oai_key = trim((string) Minz_Request::param('oai_key', ''));
      $oai_model = Minz_Request::param('oai_model', '');
      $oai_prompt = Minz_Request::param('oai_prompt', '');
      $oai_provider = Minz_Request::param('oai_provider', '');
      if (!in_array($oai_provider, ['openai', 'ollama', 'gemini'], true)) {
        $oai_provider = 'openai';
      }
      $oai_proxy_type = (string) Minz_Request::param('oai_proxy_type', 'direct');
      if (!in_array($oai_proxy_type, ['direct', 'http', 'https', 'socks5', 'socks5h'], true)) {
        $oai_proxy_type = 'direct';
      }
      $oai_proxy_host = trim((string) Minz_Request::param('oai_proxy_host', ''));
      $oai_proxy_port = trim((string) Minz_Request::param('oai_proxy_port', ''));
      $oai_proxy_username = trim((string) Minz_Request::param('oai_proxy_username', ''));
      $oai_proxy_password = (string) Minz_Request::param('oai_proxy_password', '');

      // If prompt is empty string, set to null so default can be applied
      // 如果提示词为空字符串，则设置为null以便应用默认值
      if (trim($oai_prompt) === '') {
        $oai_prompt = null;
      }

      $oai_reading_speed = filter_var(Minz_Request::param('oai_reading_speed', ''), FILTER_VALIDATE_INT);
      if (!is_int($oai_reading_speed) || $oai_reading_speed < 1) {
        $oai_reading_speed = self::READING_SPEED_DEFAULT;
      }

      // Set the configuration values
      // 设置配置值
      FreshRSS_Context::$user_conf->oai_url = $oai_url;
      if ($oai_key !== '') {
        FreshRSS_Context::$user_conf->oai_key = $oai_key;
      }
      FreshRSS_Context::$user_conf->oai_model = $oai_model;
      FreshRSS_Context::$user_conf->oai_prompt = $oai_prompt;
      FreshRSS_Context::$user_conf->oai_provider = $oai_provider;
      FreshRSS_Context::$user_conf->oai_reading_speed = $oai_reading_speed;
      FreshRSS_Context::$user_conf->oai_auto_daily_limit = ArticleSummaryState::dailyLimit(
        Minz_Request::param('oai_auto_daily_limit', FreshRSS_Context::$user_conf->oai_auto_daily_limit ?? null)
      );
      FreshRSS_Context::$user_conf->oai_proxy_type = $oai_proxy_type;
      FreshRSS_Context::$user_conf->oai_proxy_host = $oai_proxy_host;
      FreshRSS_Context::$user_conf->oai_proxy_port = $oai_proxy_port;
      FreshRSS_Context::$user_conf->oai_proxy_username = $oai_proxy_username;
      if ($oai_proxy_password !== '') {
        FreshRSS_Context::$user_conf->oai_proxy_password = $oai_proxy_password;
      }

      // Save the configuration
      // 保存配置
      FreshRSS_Context::$user_conf->save();
    }
  }

  /** Feed updates create a new Entry object; carry over our saved summary by feed/GUID. */
  public function preserveSummary(FreshRSS_Entry $entry): FreshRSS_Entry
  {
    $stored = FreshRSS_Factory::createEntryDao()?->searchByGuid($entry->feedId(), $entry->guid());
    $summary = $stored?->attributeString(ArticleSummaryStore::SUMMARY);
    if ($summary !== null) $entry->_attribute(ArticleSummaryStore::SUMMARY, $summary);
    return $entry;
  }

  public function javascriptVariables(array $vars): array
  {
    $labels = [];
    foreach (['title', 'enabled', 'minimum', 'minimum_help', 'warning', 'loading', 'load_failed', 'saving', 'save_failed'] as $key) {
      $labels[$key] = _t('ArticleSummary.automation.' . $key);
    }
    $vars['ArticleSummary'] = [
      'feedSettingsUrl' => html_entity_decode(Minz_Url::display(['c' => 'ArticleSummary', 'a' => 'feedSettings']), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
      'labels' => $labels,
    ];
    return $vars;
  }
}
