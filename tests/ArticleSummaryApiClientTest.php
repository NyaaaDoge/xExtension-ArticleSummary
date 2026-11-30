<?php

namespace Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../lib/ArticleSummaryApiClient.php';

final class ArticleSummaryApiClientTest extends TestCase
{
    public function testOpenAiRequestKeepsCredentialsOutOfBody(): void
    {
        $request = \ArticleSummaryApiClient::buildRequest([
            'provider' => 'openai',
            'url' => 'https://api.example.test',
            'api_key' => 'secret-token',
            'model' => 'summary-model',
        ], 'System prompt', 'Article text', true);

        $this->assertSame('https://api.example.test/v1/chat/completions', $request['url']);
        $this->assertContains('Authorization: Bearer secret-token', $request['headers']);
        $this->assertContains('User-Agent: FreshRSS-ArticleSummary/0.5.2', $request['headers']);
        $this->assertStringNotContainsString('secret-token', $request['body']);
        $this->assertStringContainsString('"stream":true', $request['body']);
    }

    public function testGeminiRequestEncodesKeyInServerSideUrl(): void
    {
        $request = \ArticleSummaryApiClient::buildRequest([
            'provider' => 'gemini',
            'url' => 'https://generativelanguage.example.test/v1beta',
            'api_key' => 'secret token',
            'model' => 'gemini-test',
        ], 'System prompt', 'Article text', true);

        $this->assertSame(
            'https://generativelanguage.example.test/v1beta/models/gemini-test:streamGenerateContent?key=secret%20token&alt=sse',
            $request['url']
        );
        $this->assertStringNotContainsString('secret token', $request['body']);
        $this->assertNotContains('Authorization: Bearer secret token', $request['headers']);
    }

    public function testOllamaRequestSupportsMissingApiKey(): void
    {
        $request = \ArticleSummaryApiClient::buildRequest([
            'provider' => 'ollama',
            'url' => 'http://localhost:11434',
            'model' => 'local-model',
        ], 'System prompt', 'Article text', true);

        $this->assertSame('http://localhost:11434/api/generate', $request['url']);
        $this->assertNotContains('Authorization: Bearer ', $request['headers']);
        $this->assertStringContainsString('"prompt":"Article text"', $request['body']);
    }

    public function testApiBaseUrlMustUseHttpOrHttps(): void
    {
        $this->expectException(InvalidArgumentException::class);
        \ArticleSummaryApiClient::buildRequest([
            'provider' => 'openai',
            'url' => 'file:///etc/passwd',
            'api_key' => 'secret-token',
            'model' => 'summary-model',
        ], 'System prompt', 'Article text', true);
    }

    public function testDirectConnectionExplicitlyDisablesEnvironmentProxies(): void
    {
        if (!defined('CURLOPT_PROXY')) {
            $this->markTestSkipped('PHP cURL is not available.');
        }

        foreach ([[], ['proxy_type' => 'direct'], ['proxy_type' => '']] as $config) {
            $this->assertSame([CURLOPT_PROXY => ''], \ArticleSummaryApiClient::proxyOptions($config));
        }
    }

    public function testSocks5hUsesRemoteDnsProxyMode(): void
    {
        if (!extension_loaded('curl') || !defined('CURLPROXY_SOCKS5_HOSTNAME')) {
            $this->markTestSkipped('PHP cURL SOCKS5H support is not available.');
        }

        $options = \ArticleSummaryApiClient::proxyOptions([
            'proxy_type' => 'socks5h',
            'proxy_host' => 'proxy.example.test',
            'proxy_port' => '1080',
            'proxy_username' => 'proxy-user',
            'proxy_password' => 'proxy-secret',
        ]);

        $this->assertSame(CURLPROXY_SOCKS5_HOSTNAME, $options[CURLOPT_PROXYTYPE]);
        $this->assertSame('proxy.example.test:1080', $options[CURLOPT_PROXY]);
        $this->assertSame('proxy-user:proxy-secret', $options[CURLOPT_PROXYUSERPWD]);
    }

    public function testHttpHttpsAndSocks5ProxyModesAreMapped(): void
    {
        if (!extension_loaded('curl')) {
            $this->markTestSkipped('PHP cURL is not available.');
        }
        foreach ([
            'http' => 'CURLPROXY_HTTP',
            'https' => 'CURLPROXY_HTTPS',
            'socks5' => 'CURLPROXY_SOCKS5',
        ] as $type => $constant) {
            if (!defined($constant)) {
                $this->markTestSkipped('PHP cURL does not support the ' . $type . ' proxy mode.');
            }
            $options = \ArticleSummaryApiClient::proxyOptions([
                'proxy_type' => $type,
                'proxy_host' => 'proxy.example.test',
                'proxy_port' => '8080',
            ]);
            $this->assertSame(constant($constant), $options[CURLOPT_PROXYTYPE]);
        }
    }

    public function testProviderStreamFramesAreNormalizedToText(): void
    {
        $this->assertSame('Hello', $this->parseStreamText(
            'openai',
            'data: {"choices":[{"delta":{"content":"Hello"}}]}'
        ));
        $this->assertSame('Hello', $this->parseStreamText(
            'ollama',
            '{"response":"Hello","done":false}'
        ));
        $this->assertSame('Hello', $this->parseStreamText(
            'gemini',
            'data: {"candidates":[{"content":{"parts":[{"text":"Hello"}]}}]}'
        ));
    }

    private function parseStreamText(string $provider, string $line): string
    {
        $client = new \ArticleSummaryApiClient();
        $method = new \ReflectionMethod($client, 'consumeStreamLine');
        $error = null;
        $receivedText = false;
        $text = '';
        $onText = static function (string $chunk) use (&$text): void {
            $text .= $chunk;
        };
        $arguments = [$provider, $line, $onText, &$error, &$receivedText, []];
        $method->invokeArgs($client, $arguments);
        $this->assertNull($error);
        $this->assertTrue($receivedText);
        return $text;
    }
}
