<?php

/**
 * Server-side client for the supported AI providers.
 */
final class ArticleSummaryApiClient
{
  private const USER_AGENT = 'FreshRSS-ArticleSummary/0.5.2';
  private const SUMMARY_TIMEOUT_SECONDS = 240;
  private const CONNECTION_TIMEOUT_SECONDS = 30;

  /**
   * Build an HTTP request for one of the supported provider APIs.
   *
   * @return array{url: string, headers: array<int, string>, body: string, provider: string}
   */
  public static function buildRequest(array $config, string $systemPrompt, string $userPrompt, bool $stream): array
  {
    $provider = (string) ($config['provider'] ?? 'openai');
    if (!in_array($provider, ['openai', 'ollama', 'gemini'], true)) {
      throw new InvalidArgumentException('Unsupported AI provider.');
    }

    $baseUrl = self::normalizeBaseUrl((string) ($config['url'] ?? ''));
    $model = trim((string) ($config['model'] ?? ''));
    $apiKey = trim((string) ($config['api_key'] ?? ''));
    if ($model === '') {
      throw new InvalidArgumentException('Enter a model name before sending a request.');
    }
    if ($provider !== 'ollama' && $apiKey === '') {
      throw new InvalidArgumentException('Enter an API key before sending a request.');
    }

    $headers = [
      'Content-Type: application/json',
      'User-Agent: ' . self::USER_AGENT,
    ];
    $query = [];
    if ($provider === 'ollama') {
      $url = $baseUrl . '/api/generate';
      if ($apiKey !== '') {
        $headers[] = 'Authorization: Bearer ' . $apiKey;
      }
      $payload = [
        'model' => $model,
        'system' => $systemPrompt,
        'prompt' => $userPrompt,
        'stream' => $stream,
      ];
      if (!$stream) {
        $payload['options'] = ['num_predict' => 16];
      }
    } elseif ($provider === 'gemini') {
      $versionedUrl = self::versionedBaseUrl($baseUrl, true);
      $url = $versionedUrl . '/models/' . rawurlencode($model)
        . ($stream ? ':streamGenerateContent' : ':generateContent');
      $query['key'] = $apiKey;
      if ($stream) {
        $query['alt'] = 'sse';
      }
      $payload = [
        'systemInstruction' => ['parts' => [['text' => $systemPrompt]]],
        'contents' => [['parts' => [['text' => $userPrompt]]]],
      ];
      if (!$stream) {
        $payload['generationConfig'] = ['maxOutputTokens' => 16];
      }
    } else {
      $url = self::versionedBaseUrl($baseUrl, false) . '/chat/completions';
      $headers[] = 'Authorization: Bearer ' . $apiKey;
      $payload = [
        'model' => $model,
        'messages' => [
          ['role' => 'system', 'content' => $systemPrompt],
          ['role' => 'user', 'content' => $userPrompt],
        ],
        'max_tokens' => $stream ? 2048 : 16,
        'temperature' => 0.7,
        'n' => 1,
        'stream' => $stream,
      ];
    }

    if ($query !== []) {
      $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    return [
      'url' => $url,
      'headers' => $headers,
      'body' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
      'provider' => $provider,
    ];
  }

  /**
   * Return the cURL options needed for the configured outbound proxy.
   *
   * @return array<int, mixed>
   */
  public static function proxyOptions(array $config): array
  {
    $type = strtolower(trim((string) ($config['proxy_type'] ?? 'direct')));
    if ($type === '' || $type === 'direct') {
      // Explicitly disable proxies inherited from the server environment.
      return defined('CURLOPT_PROXY') ? [CURLOPT_PROXY => ''] : [];
    }
    if (!defined('CURLOPT_PROXY')) {
      throw new RuntimeException('PHP cURL is required for proxy connections.');
    }

    $proxyTypes = [
      'http' => 'CURLPROXY_HTTP',
      'https' => 'CURLPROXY_HTTPS',
      'socks5' => 'CURLPROXY_SOCKS5',
      'socks5h' => 'CURLPROXY_SOCKS5_HOSTNAME',
    ];
    if (!isset($proxyTypes[$type])) {
      throw new InvalidArgumentException('Choose a supported proxy type.');
    }
    if (!defined($proxyTypes[$type])) {
      throw new RuntimeException('The installed PHP cURL library does not support this proxy type.');
    }

    $host = trim((string) ($config['proxy_host'] ?? ''));
    $port = filter_var($config['proxy_port'] ?? null, FILTER_VALIDATE_INT);
    if ($host === '' || preg_match('/[\x00-\x20\/@?#]/', $host) === 1 || !is_int($port) || $port < 1 || $port > 65535) {
      throw new InvalidArgumentException('Enter a valid proxy host and port.');
    }
    if (str_contains($host, ':') && !str_starts_with($host, '[')) {
      $host = '[' . $host . ']';
    }

    $options = [
      CURLOPT_PROXY => $host . ':' . $port,
      CURLOPT_PROXYTYPE => constant($proxyTypes[$type]),
    ];
    $username = (string) ($config['proxy_username'] ?? '');
    $password = (string) ($config['proxy_password'] ?? '');
    if ($username !== '' || $password !== '') {
      $options[CURLOPT_PROXYUSERPWD] = $username . ':' . $password;
      if ($type === 'http' || $type === 'https') {
        $options[CURLOPT_PROXYAUTH] = CURLAUTH_BASIC;
      }
    }

    return $options;
  }

  /**
   * Send a short non-streaming generation request to verify the current configuration.
   *
   * @return array{success: bool, message: string}
   */
  public function testConnection(array $config): array
  {
    if (!function_exists('curl_init')) {
      return ['success' => false, 'message' => 'PHP cURL is required for server-side API requests.'];
    }

    try {
      $request = self::buildRequest($config, 'Reply only with OK.', 'Connectivity test. Reply only with OK.', false);
      $options = $this->baseCurlOptions($request, $config, self::CONNECTION_TIMEOUT_SECONDS);
      $options[CURLOPT_RETURNTRANSFER] = true;
      $handle = curl_init($request['url']);
      if ($handle === false) {
        return ['success' => false, 'message' => 'Could not initialize the API connection.'];
      }

      curl_setopt_array($handle, $options);
      $body = curl_exec($handle);
      $curlError = curl_error($handle);
      $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
      curl_close($handle);

      if (!is_string($body)) {
        return ['success' => false, 'message' => $this->sanitize($curlError ?: 'The API connection failed.', $config)];
      }
      if ($status < 200 || $status >= 300) {
        return ['success' => false, 'message' => $this->httpErrorMessage($status, $body, $config)];
      }

      $response = json_decode($body, true);
      if (!is_array($response)) {
        return ['success' => false, 'message' => 'The API returned an invalid response.'];
      }
      $providerError = $this->providerError($response);
      if ($providerError !== null) {
        return ['success' => false, 'message' => $this->sanitize($providerError, $config)];
      }
      if ($this->generatedText($request['provider'], $response) === '') {
        return ['success' => false, 'message' => 'The API connected but returned no generated text. Check the model and endpoint.'];
      }

      return ['success' => true, 'message' => 'Connection successful.'];
    } catch (InvalidArgumentException | RuntimeException $error) {
      return ['success' => false, 'message' => $this->sanitize($error->getMessage(), $config)];
    } catch (JsonException $error) {
      return ['success' => false, 'message' => 'Could not encode the API request.'];
    }
  }

  /**
   * Stream generated text while translating provider-specific events into plain text chunks.
   *
   * @return array{success: bool, message?: string}
   */
  public function streamSummary(array $config, string $systemPrompt, string $userPrompt, callable $onText, ?callable $beforeRequest = null): array
  {
    if (!function_exists('curl_init')) {
      return ['success' => false, 'message' => 'PHP cURL is required for server-side API requests.'];
    }

    try {
      $request = self::buildRequest($config, $systemPrompt, $userPrompt, true);
      $options = $this->baseCurlOptions($request, $config, self::SUMMARY_TIMEOUT_SECONDS);
      $buffer = '';
      $errorBody = '';
      $streamError = null;
      $httpStatus = 0;
      $receivedText = false;
      $completed = false;
      $handle = curl_init($request['url']);
      if ($handle === false) {
        return ['success' => false, 'message' => 'Could not initialize the API connection.'];
      }

      $options[CURLOPT_HEADERFUNCTION] = static function ($curl, string $line) use (&$httpStatus): int {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $line, $matches) === 1) {
          $httpStatus = (int) $matches[1];
        }
        return strlen($line);
      };
      $options[CURLOPT_WRITEFUNCTION] = function ($curl, string $chunk) use (
        &$buffer,
        &$errorBody,
        &$streamError,
        &$httpStatus,
        &$receivedText,
        &$completed,
        $request,
        $config,
        $onText
      ): int {
        if (connection_aborted()) {
          return 0;
        }
        if ($httpStatus < 200 || $httpStatus >= 300) {
          $errorBody .= $chunk;
          return strlen($chunk);
        }

        $buffer .= $chunk;
        while (($newline = strpos($buffer, "\n")) !== false) {
          $line = trim(substr($buffer, 0, $newline));
          $buffer = substr($buffer, $newline + 1);
          $this->consumeStreamLine($request['provider'], $line, $onText, $streamError, $receivedText, $config, $completed);
        }
        return strlen($chunk);
      };

      curl_setopt_array($handle, $options);
      if ($beforeRequest !== null) $beforeRequest();
      $result = curl_exec($handle);
      $curlError = curl_error($handle);
      $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
      curl_close($handle);

      if ($buffer !== '') {
        $this->consumeStreamLine($request['provider'], trim($buffer), $onText, $streamError, $receivedText, $config, $completed);
      }
      if ($status < 200 || $status >= 300) {
        return ['success' => false, 'message' => $this->httpErrorMessage($status, $errorBody, $config)];
      }
      if ($result === false) {
        return ['success' => false, 'message' => $this->sanitize($curlError ?: 'The API connection failed.', $config)];
      }
      if ($streamError !== null) {
        return ['success' => false, 'message' => $this->sanitize($streamError, $config)];
      }
      if (!$receivedText) {
        return ['success' => false, 'message' => 'The API returned no generated text.'];
      }
      if (!$completed) {
        return ['success' => false, 'message' => 'The API summary stream ended before completion.'];
      }

      return ['success' => true];
    } catch (InvalidArgumentException | RuntimeException $error) {
      return ['success' => false, 'message' => $this->sanitize($error->getMessage(), $config)];
    } catch (JsonException $error) {
      return ['success' => false, 'message' => 'Could not encode the API request.'];
    }
  }

  /** @return array<int, mixed> */
  private function baseCurlOptions(array $request, array $config, int $timeoutSeconds): array
  {
    $options = [
      CURLOPT_POST => true,
      CURLOPT_HTTPHEADER => $request['headers'],
      CURLOPT_POSTFIELDS => $request['body'],
      CURLOPT_CONNECTTIMEOUT => 15,
      CURLOPT_TIMEOUT => $timeoutSeconds,
      CURLOPT_FOLLOWLOCATION => false,
      CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    ];
    foreach (self::proxyOptions($config) as $option => $value) {
      $options[$option] = $value;
    }
    return $options;
  }

  private static function normalizeBaseUrl(string $url): string
  {
    $url = rtrim(trim($url), '/');
    $parts = parse_url($url);
    if (
      $parts === false
      || !isset($parts['scheme'], $parts['host'])
      || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)
      || isset($parts['user'])
      || isset($parts['pass'])
      || isset($parts['query'])
      || isset($parts['fragment'])
    ) {
      throw new InvalidArgumentException('Enter a valid HTTP or HTTPS API base URL without credentials, query, or fragment.');
    }
    return $url;
  }

  private static function versionedBaseUrl(string $baseUrl, bool $gemini): string
  {
    if (preg_match('/\/v\d+(?:beta)?$/i', $baseUrl) === 1) {
      return $baseUrl;
    }
    return $baseUrl . ($gemini ? '/v1beta' : '/v1');
  }

  private function consumeStreamLine(
    string $provider,
    string $line,
    callable $onText,
    ?string &$streamError,
    bool &$receivedText,
    array $config,
    ?bool &$completed = null
  ): void {
    if ($line === 'data: [DONE]') {
      $completed = true;
      return;
    }
    if ($line === '') {
      return;
    }

    if ($provider !== 'ollama') {
      if (!str_starts_with($line, 'data:')) {
        return;
      }
      $line = trim(substr($line, 5));
      if ($line === '' || $line === '[DONE]') {
        return;
      }
    }

    $event = json_decode($line, true);
    if (!is_array($event)) {
      $streamError = 'The API returned an invalid summary event.';
      return;
    }
    $error = $this->providerError($event);
    if ($error !== null) {
      $streamError = $this->sanitize($error, $config);
      return;
    }
    if ($provider === 'openai' && ($event['choices'][0]['finish_reason'] ?? '') === 'content_filter') {
      $streamError = 'The API blocked the summary before completion.';
      return;
    }
    if (($provider === 'openai' && !empty($event['choices'][0]['finish_reason']))
      || ($provider === 'ollama' && ($event['done'] ?? false) === true)
      || ($provider === 'gemini' && in_array($event['candidates'][0]['finishReason'] ?? '', ['STOP', 'MAX_TOKENS'], true))) {
      $completed = true;
    }

    $text = '';
    if ($provider === 'openai') {
      $text = (string) ($event['choices'][0]['delta']['content'] ?? '');
    } elseif ($provider === 'ollama') {
      $text = (string) ($event['response'] ?? '');
    } else {
      foreach (($event['candidates'][0]['content']['parts'] ?? []) as $part) {
        if (isset($part['text']) && is_string($part['text'])) {
          $text .= $part['text'];
        }
      }
    }

    if ($text !== '') {
      $receivedText = true;
      $onText($text);
    }
  }

  private function httpErrorMessage(int $status, string $body, array $config): string
  {
    $message = $this->providerError(json_decode($body, true));
    if ($message === null) {
      $message = trim(strip_tags($body));
    }
    if ($message === '') {
      $message = 'The API request failed.';
    }
    $message = $this->sanitize($message, $config);
    return $status > 0 ? 'API error (' . $status . '): ' . $message : $message;
  }

  private function providerError(mixed $response): ?string
  {
    if (!is_array($response) || !isset($response['error'])) {
      return null;
    }
    $error = $response['error'];
    if (is_array($error)) {
      $message = $error['message'] ?? $error['status'] ?? null;
      return is_scalar($message) ? (string) $message : 'The API returned an error.';
    }
    return is_scalar($error) ? (string) $error : 'The API returned an error.';
  }

  private function generatedText(string $provider, array $response): string
  {
    if ($provider === 'openai') {
      $content = $response['choices'][0]['message']['content'] ?? $response['choices'][0]['text'] ?? '';
      if (is_string($content)) {
        return trim($content);
      }
      if (is_array($content)) {
        return trim(implode('', array_filter(array_map(
          static fn ($part): string => is_array($part) ? (string) ($part['text'] ?? '') : '',
          $content
        ))));
      }
      return '';
    }
    if ($provider === 'ollama') {
      return trim((string) ($response['response'] ?? ''));
    }
    foreach (($response['candidates'][0]['content']['parts'] ?? []) as $part) {
      if (isset($part['text']) && is_string($part['text'])) {
        return trim($part['text']);
      }
    }
    return '';
  }

  private function sanitize(string $message, array $config): string
  {
    foreach (['api_key', 'proxy_password'] as $secretKey) {
      $secret = (string) ($config[$secretKey] ?? '');
      if ($secret !== '') {
        $message = str_replace($secret, '[redacted]', $message);
      }
    }
    return $message;
  }
}
