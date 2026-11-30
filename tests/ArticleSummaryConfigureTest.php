<?php

namespace {
    require_once __DIR__ . '/../phpstan-bootstrap.php';
    require_once __DIR__ . '/../extension.php';

    if (!function_exists('_url')) {
        function _url(string $controller, string $action, int|string ...$args): string
        {
            return './?c=extension&amp;a=configure';
        }
    }
}

namespace Tests {
    use PHPUnit\Framework\TestCase;

    final class ArticleSummaryConfigureTest extends TestCase
    {
        public function testConnectionButtonPreservesActionInRenderedUrl(): void
        {
            $previousConfig = \FreshRSS_Context::$user_conf;
            $previousUrl = \Minz_Url::$displayUrl;
            \FreshRSS_Context::$user_conf = (object) [
                'oai_url' => 'https://api.example.test',
                'oai_key' => null,
                'oai_model' => 'summary-model',
                'oai_prompt' => 'Summarize this.',
                'oai_provider' => 'openai',
                'oai_proxy_type' => 'direct',
                'oai_reading_speed' => 400,
            ];
            \Minz_Url::$displayUrl = './?c=ArticleSummary&amp;a=testConnection';
            $view = new class {
                public function getName(): string
                {
                    return 'ArticleSummary';
                }

                public function render(): void
                {
                    include __DIR__ . '/../configure.phtml';
                }
            };

            ob_start();
            try {
                $view->render();
                $html = ob_get_contents();
            } finally {
                ob_end_clean();
                \FreshRSS_Context::$user_conf = $previousConfig;
                \Minz_Url::$displayUrl = $previousUrl;
            }

            $dom = new \DOMDocument();
            @$dom->loadHTML($html);
            $button = $dom->getElementById('oai-test-connection');
            $this->assertNotNull($button);
            $url = $button->getAttribute('data-test-url');
            parse_str(parse_url($url, PHP_URL_QUERY), $params);

            $this->assertSame('ArticleSummary', $params['c'] ?? null);
            $this->assertSame('testConnection', $params['a'] ?? null);
            $this->assertArrayNotHasKey('amp;a', $params);
        }
    }
}
