<?php

require_once __DIR__ . '/../lib/ArticleSummaryApiClient.php';
require_once __DIR__ . '/../lib/ArticleSummaryStore.php';
require_once __DIR__ . '/../lib/ArticleSummaryState.php';

/**
 * Article Summary Controller
 * 文章总结控制器
 */
final class FreshExtension_ArticleSummary_Controller extends Minz_ActionController {
  /**
   * Handle the summarize action
   * 处理总结动作
   */
  public function summarizeAction(): void {
    $this->discardLayoutOutput();
    if (!$this->requireAccess()) return;
    if (!Minz_Request::isPost()) {
      $this->sendJsonError('POST is required.', 405);
      return;
    }
    if (!$this->hasValidCsrfToken()) {
      $this->sendJsonError('The request token is invalid. Reload FreshRSS and try again.', 403);
      return;
    }
    $lock = null;
    try {
      $entryId = $this->requestString('id', '');
      $entryDao = FreshRSS_Factory::createEntryDao();
      $entry = $entryDao?->searchById($entryId);
      if ($entry === null) {
        $this->sendJsonError('Article not found.', 404);
        return;
      }
      $automatic = $this->requestString('automatic', '') === '1';
      $regenerate = !$automatic && $this->requestString('regenerate', '') === '1';
      $cached = $entry->attributeString(ArticleSummaryStore::SUMMARY) ?? '';
      if ($cached !== '' && !$regenerate) {
        $this->sendCachedSummary($cached);
        return;
      }
      $lock = ArticleSummaryState::lockArticle($entryId);
      // Another tab may have saved a summary between our first lookup and acquiring the lock.
      $entry = $entryDao?->searchById($entryId);
      if ($entry === null) {
        $this->sendJsonError('Article not found.', 404);
        return;
      }
      $cached = $entry->attributeString(ArticleSummaryStore::SUMMARY) ?? '';
      if ($cached !== '' && (!$regenerate || $this->requestString('revision', '') !== hash('sha256', $cached))) {
        $this->sendCachedSummary($cached);
        return;
      }
      if ($automatic) {
        $settings = ArticleSummaryState::feedSettings($entry->feed());
        if (!$settings['enabled'] || ArticleSummaryExtension::countVisibleCharacters($entry->content()) < $settings['min_characters']) {
          $this->sendJsonError(_t('ArticleSummary.status.not_eligible'), 409);
          return;
        }
      }
      $this->generateSummary($entry, $automatic);
    } catch (RuntimeException $error) {
      $busy = $error->getCode() === 409;
      if (!$busy) $this->logError('Summary request failed', $error);
      $this->sendJsonError($busy ? $error->getMessage() : _t('ArticleSummary.status.storage_failed'), $busy ? 409 : 500);
    } catch (Throwable $error) {
      $this->logError('Summary request failed', $error);
      $this->sendJsonError(_t('ArticleSummary.status.storage_failed'), 500);
    } finally {
      ArticleSummaryState::release($lock);
    }
  }

  private function generateSummary(FreshRSS_Entry $entry, bool $automatic): void
  {
    $config = $this->storedConfiguration();
    $systemPrompt = (string) ($config['prompt'] ?? '');
    if (trim((string) ($config['url'] ?? '')) === '' || trim((string) ($config['model'] ?? '')) === '' || trim($systemPrompt) === '') {
      $this->sendJsonError('Complete the API URL, model, and prompt in the extension settings.', 400);
      return;
    }
    if (($config['provider'] ?? 'openai') !== 'ollama' && trim((string) ($config['api_key'] ?? '')) === '') {
      $this->sendJsonError('Enter an API key in the extension settings.', 400);
      return;
    }

    $userPrompt = 'Title: ' . $entry->title() . "\nAuthor: " . $entry->author()
      . "\n\nContent: " . $this->htmlToMarkdown($entry->content());
    try {
      ArticleSummaryApiClient::buildRequest($config, $systemPrompt, $userPrompt, true);
      ArticleSummaryApiClient::proxyOptions($config);
    } catch (InvalidArgumentException | RuntimeException $error) {
      $this->sendJsonError($error->getMessage(), 400);
      return;
    }

    if (!function_exists('curl_init')) {
      $this->logError('Summary generation unavailable', 'PHP cURL is not enabled.');
      $this->sendJsonError('PHP cURL is required for server-side API requests.', 500);
      return;
    }

    $store = new ArticleSummaryStore();
    $summary = '';
    $this->startEventStream();
    try {
      $result = (new ArticleSummaryApiClient())->streamSummary(
        $config,
        $systemPrompt,
        $userPrompt,
        function (string $text) use (&$summary): void {
          $summary .= $text;
          $this->writeStreamEvent(['text' => $text]);
        },
        $automatic ? static function (): void {
          ArticleSummaryState::reserveAutomaticCall(
            ArticleSummaryState::userPath('usage.json'),
            ArticleSummaryState::dailyLimit(FreshRSS_Context::$user_conf->oai_auto_daily_limit ?? null),
            ArticleSummaryState::day(FreshRSS_Context::$user_conf->timezone ?? null)
          );
        } : null
      );
      if (!$result['success']) {
        $this->logError('Summary API request failed', (string) ($result['message'] ?? 'The API request failed.'), $config);
        $this->writeStreamEvent(['error' => $result['message'] ?? 'The API request failed.']);
      } elseif (trim($summary) === '' || !$store->saveSummary($entry->id(), $summary)) {
        $this->logError('Summary could not be saved', 'The summary store rejected the generated result.');
        $this->writeStreamEvent(['error' => _t('ArticleSummary.status.storage_failed')]);
      } else {
        $this->writeStreamEvent(['saved' => true, 'revision' => hash('sha256', $summary)]);
      }
    } catch (Throwable $error) {
      $this->logError('Summary generation failed', $error, $config);
      $this->writeStreamEvent(['error' => _t('ArticleSummary.status.storage_failed')]);
    }
    $this->writeStreamEvent('[DONE]');
  }

  private function sendCachedSummary(string $summary): void
  {
    $this->startEventStream();
    $this->writeStreamEvent(['text' => $summary]);
    $this->writeStreamEvent(['saved' => true, 'revision' => hash('sha256', $summary)]);
    $this->writeStreamEvent('[DONE]');
  }

  /** Read/save only this extension's feed attributes; native feed settings are never replaced. */
  public function feedSettingsAction(): void
  {
    $this->discardLayoutOutput();
    if (!$this->requireAccess()) return;
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'POST'], true)) {
      $this->sendJsonError('GET or POST is required.', 405);
      return;
    }
    if (Minz_Request::isPost() && !$this->hasValidCsrfToken()) {
      $this->sendJsonError('The request token is invalid. Reload FreshRSS and try again.', 403);
      return;
    }
    $id = filter_var($this->requestString('id', ''), FILTER_VALIDATE_INT);
    $feed = is_int($id) && $id > 0 ? FreshRSS_Factory::createFeedDao()?->searchById($id) : null;
    if ($feed === null) {
      $this->sendJsonError('Feed not found.', 404);
      return;
    }
    $settings = ArticleSummaryState::feedSettings($feed);
    if (Minz_Request::isPost()) {
      $minimum = filter_var($this->requestString('min_characters', ''), FILTER_VALIDATE_INT);
      if (!is_int($minimum) || $minimum < 0 || !in_array($this->requestString('enabled', ''), ['0', '1'], true)) {
        $this->sendJsonError(_t('ArticleSummary.automation.invalid'), 400);
        return;
      }
      $settings = ['enabled' => $this->requestString('enabled', '') === '1', 'min_characters' => $minimum];
      try {
        if (!(new ArticleSummaryStore())->saveFeedSettings($id, $settings)) {
          $this->logError('Feed summary settings could not be saved', 'The settings store rejected the update.');
          $this->sendJsonError(_t('ArticleSummary.automation.save_failed'), 500);
          return;
        }
      } catch (Throwable $error) {
        $this->logError('Feed summary settings could not be saved', $error);
        $this->sendJsonError(_t('ArticleSummary.automation.save_failed'), 500);
        return;
      }
    }
    $this->sendJson(['success' => true, 'settings' => $settings], 200);
  }

  /** Test a provider connection using the current settings form without saving them. */
  public function testConnectionAction(): void
  {
    $this->discardLayoutOutput();
    if (!$this->requireAccess()) return;
    if (!Minz_Request::isPost()) {
      $this->sendJsonError('POST is required.', 405);
      return;
    }
    if (!$this->hasValidCsrfToken()) {
      $this->sendJsonError('The request token is invalid. Reload FreshRSS and try again.', 403);
      return;
    }
    $config = $this->configurationFromRequest();
    $result = (new ArticleSummaryApiClient())->testConnection($config);
    if (!$result['success']) {
      $this->logError('API connection test failed', $result['message'], $config);
    }
    $status = $result['success'] ? 200 : 400;
    $this->sendJson($result, $status);
  }

  private function requireAccess(): bool
  {
    if (FreshRSS_Auth::hasAccess()) return true;
    $this->sendJsonError('Authentication is required.', 403);
    return false;
  }

  private function storedConfiguration(): array
  {
    $userConfig = FreshRSS_Context::$user_conf;
    return [
      'provider' => (string) ($userConfig->oai_provider ?: 'openai'),
      'url' => (string) ($userConfig->oai_url ?? ''),
      'api_key' => (string) ($userConfig->oai_key ?? ''),
      'model' => (string) ($userConfig->oai_model ?? ''),
      'prompt' => (string) ($userConfig->oai_prompt ?? ''),
      'proxy_type' => (string) ($userConfig->oai_proxy_type ?: 'direct'),
      'proxy_host' => (string) ($userConfig->oai_proxy_host ?? ''),
      'proxy_port' => (string) ($userConfig->oai_proxy_port ?? ''),
      'proxy_username' => (string) ($userConfig->oai_proxy_username ?? ''),
      'proxy_password' => (string) ($userConfig->oai_proxy_password ?? ''),
    ];
  }

  private function configurationFromRequest(): array
  {
    $config = $this->storedConfiguration();
    foreach (['provider', 'url', 'model', 'proxy_type', 'proxy_host', 'proxy_port', 'proxy_username'] as $name) {
      $value = $this->requestString('oai_' . $name, null);
      if ($value !== null) {
        $config[$name] = trim($value);
      }
    }
    $apiKey = trim($this->requestString('oai_key', ''));
    if ($apiKey !== '') {
      $config['api_key'] = $apiKey;
    }
    $proxyPassword = $this->requestString('oai_proxy_password', '');
    if ($proxyPassword !== '') {
      $config['proxy_password'] = $proxyPassword;
    }
    return $config;
  }

  private function requestString(string $name, ?string $default): ?string
  {
    $value = Minz_Request::param($name, $default);
    if (is_string($value) || is_numeric($value)) {
      return (string) $value;
    }
    return $default;
  }

  private function hasValidCsrfToken(): bool
  {
    $provided = $this->requestString('_csrf', '');
    $expected = (string) FreshRSS_Auth::csrfToken();
    return $expected !== '' && $provided !== null && hash_equals($expected, $provided);
  }

  private function discardLayoutOutput(): void
  {
    ob_start();
    $this->view->_layout(null);
    ob_end_clean();
  }

  private function sendJsonError(string $message, int $status): void
  {
    $this->sendJson(['success' => false, 'message' => $message], $status);
  }

  private function logError(string $context, Throwable|string $error, ?array $config = null): void
  {
    $message = $error instanceof Throwable
      ? get_class($error) . ': ' . $error->getMessage()
      : $error;
    foreach (['api_key', 'proxy_username', 'proxy_password'] as $secretKey) {
      $secret = (string) ($config[$secretKey] ?? '');
      if ($secret !== '') {
        $message = str_replace([$secret, rawurlencode($secret)], '[redacted]', $message);
      }
    }
    $message = preg_replace('/[\r\n]+/', ' ', $message) ?? $message;
    $line = '[ArticleSummary] ' . $context . ': ' . $message;
    if (class_exists('Minz_Log') && method_exists('Minz_Log', 'error')) {
      Minz_Log::error($line);
    } else {
      error_log($line);
    }
  }

  private function sendJson(array $response, int $status): void
  {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
  }

  private function startEventStream(): void
  {
    while (ob_get_level() > 0) {
      ob_end_clean();
    }
    @ini_set('zlib.output_compression', '0');
    @set_time_limit(250);
    http_response_code(200);
    header('Content-Type: text/event-stream; charset=utf-8');
    header('Cache-Control: no-cache, no-transform');
    header('X-Accel-Buffering: no');
    echo ": connected\n\n";
    flush();
  }

  private function writeStreamEvent(array|string $event): void
  {
    $data = is_string($event)
      ? $event
      : json_encode($event, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    echo 'data: ' . $data . "\n\n";
    if (ob_get_level() > 0) {
      @ob_flush();
    }
    flush();
  }

  /**
   * Convert HTML content to Markdown format
   * 将HTML内容转换为Markdown格式
   * 
   * @param string $content HTML content to convert
   * @return string Markdown formatted content
   */
  private function htmlToMarkdown(string $content): string {
    // Create DOMDocument object
    $dom = new DOMDocument();
    libxml_use_internal_errors(true); // Ignore HTML parsing errors
    $dom->loadHTML('<?xml encoding="UTF-8">' . $content);
    libxml_clear_errors();

    // Create XPath object
    $xpath = new DOMXPath($dom);

    // Get all nodes
    $nodes = $xpath->query('//body/*');

    // Process all nodes
    $markdown = '';
    foreach ($nodes as $node) {
      $markdown .= $this->processNode($node, $xpath);
    }

    // Remove extra line breaks
    $markdown = preg_replace('/(\n){3,}/', "\n\n", $markdown);
    
    return $markdown;
  }

  /**
   * Process a single DOM node and convert it to Markdown
   * 处理单个DOM节点并将其转换为Markdown
   * 
   * @param DOMNode $node The DOM node to process
   * @param DOMXPath $xpath XPath object for querying nodes
   * @param int $indentLevel Indentation level for nested elements
   * @return string Markdown formatted content
   */
  private function processNode(?DOMNode $node, DOMXPath $xpath, int $indentLevel = 0): string {
    if ($node === null) {
      return '';
    }
    $markdown = '';

    // Process text nodes
    if ($node->nodeType === XML_TEXT_NODE) {
      // Normalize whitespace to single space, don't completely remove
      $markdown .= preg_replace('/\s+/', ' ', $node->nodeValue);
    }

    // Process element nodes
    if ($node->nodeType === XML_ELEMENT_NODE) {
      switch ($node->nodeName) {
        case 'p':
        case 'div':
          foreach ($node->childNodes as $child) {
            $markdown .= $this->processNode($child, $xpath, $indentLevel);
          }
          $markdown .= "\n\n";
          break;
        case 'h1':
          $markdown .= "# ";
          $markdown .= $this->processNode($node->firstChild, $xpath);
          $markdown .= "\n\n";
          break;
        case 'h2':
          $markdown .= "## ";
          $markdown .= $this->processNode($node->firstChild, $xpath);
          $markdown .= "\n\n";
          break;
        case 'h3':
          $markdown .= "### ";
          $markdown .= $this->processNode($node->firstChild, $xpath);
          $markdown .= "\n\n";
          break;
        case 'h4':
          $markdown .= "#### ";
          $markdown .= $this->processNode($node->firstChild, $xpath);
          $markdown .= "\n\n";
          break;
        case 'h5':
          $markdown .= "##### ";
          $markdown .= $this->processNode($node->firstChild, $xpath);
          $markdown .= "\n\n";
          break;
        case 'h6':
          $markdown .= "###### ";
          $markdown .= $this->processNode($node->firstChild, $xpath);
          $markdown .= "\n\n";
          break;
        case 'a':
          // Convert links to code-style text instead of markdown links
          // 将链接转换为代码风格的文本而不是markdown链接
          $markdown .= "`";
          $markdown .= $this->processNode($node->firstChild, $xpath);
          $markdown .= "`";
          break;
        case 'img':
          $alt = $node->getAttribute('alt');
          $markdown .= "img: `" . $alt . "`";
          break;
        case 'strong':
        case 'b':
          $markdown .= "**";
          $markdown .= $this->processNode($node->firstChild, $xpath);
          $markdown .= "**";
          break;
        case 'em':
        case 'i':
          $markdown .= "*";
          $markdown .= $this->processNode($node->firstChild, $xpath);
          $markdown .= "*";
          break;
        case 'ul':
        case 'ol':
          $markdown .= "\n";
          foreach ($node->childNodes as $child) {
            if ($child->nodeName === 'li') {
              $markdown .= str_repeat("  ", $indentLevel) . "- ";
              $markdown .= $this->processNode($child, $xpath, $indentLevel + 1);
              $markdown .= "\n";
            }
          }
          $markdown .= "\n";
          break;
        case 'li':
          // Only process children - the parent ul/ol handles the bullet and newline
          foreach ($node->childNodes as $child) {
            $markdown .= $this->processNode($child, $xpath, $indentLevel + 1);
          }
          break;
        case 'br':
          $markdown .= "\n";
          break;
        case 'audio':
        case 'video':
          $alt = $node->getAttribute('alt');
          $markdown .= "[" . ($alt ? $alt : 'Media') . "]";
          break;
        default:
          // Tags not considered, only the text inside is kept
          // 不处理的标签，只保留内部文本
          foreach ($node->childNodes as $child) {
            $markdown .= $this->processNode($child, $xpath, $indentLevel);
          }
          break;
      }
    }

    return $markdown;
  }
}
