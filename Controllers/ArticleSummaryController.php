<?php

require_once __DIR__ . '/../lib/ArticleSummaryApiClient.php';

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
    if (!Minz_Request::isPost()) {
      $this->sendJsonError('POST is required.', 405);
      return;
    }
    if (!$this->hasValidCsrfToken()) {
      $this->sendJsonError('The request token is invalid. Reload FreshRSS and try again.', 403);
      return;
    }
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

    $entryId = Minz_Request::param('id');
    if (!is_string($entryId) && !is_int($entryId)) {
      $this->sendJsonError('Article not found.', 404);
      return;
    }
    $entryDao = FreshRSS_Factory::createEntryDao();
    $entry = $entryDao === null ? null : $entryDao->searchById((string) $entryId);
    if ($entry === null) {
      $this->sendJsonError('Article not found.', 404);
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
      $this->sendJsonError('PHP cURL is required for server-side API requests.', 500);
      return;
    }

    $this->startEventStream();
    $result = (new ArticleSummaryApiClient())->streamSummary(
      $config,
      $systemPrompt,
      $userPrompt,
      function (string $text): void {
        $this->writeStreamEvent(['text' => $text]);
      }
    );
    if (!$result['success']) {
      $this->writeStreamEvent(['error' => $result['message'] ?? 'The API request failed.']);
    }
    $this->writeStreamEvent('[DONE]');
  }

  /** Test a provider connection using the current settings form without saving them. */
  public function testConnectionAction(): void
  {
    $this->discardLayoutOutput();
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
    $status = $result['success'] ? 200 : 400;
    $this->sendJson($result, $status);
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
    $this->view->_layout(false);
    ob_end_clean();
  }

  private function sendJsonError(string $message, int $status): void
  {
    $this->sendJson(['success' => false, 'message' => $message], $status);
  }

  private function sendJson(array $response, int $status): void
  {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
  }

  private function startEventStream(): void
  {
    while (ob_get_level() > 0) {
      ob_end_clean();
    }
    @ini_set('zlib.output_compression', '0');
    @set_time_limit(610);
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
