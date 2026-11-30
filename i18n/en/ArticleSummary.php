<?php
return array(
    'config' => array(
        'ai_provider' => 'Choose AI Provider',
        'base_url' => 'Base URL (http(s)://oai.com/) without \'v1\'',
        'api_key' => 'API Key',
        'api_key_saved' => 'An API key is saved, but is not shown here. Leave this blank and save to keep using it, or enter a new key and save to replace it.',
        'api_key_empty' => 'For providers that require an API key, enter it here. Saved keys are not shown in this field; leave it blank and save to keep an existing key, or enter a key for a first-time setup.',
        'model_name' => 'Model Name',
        'prompt' => 'Prompt (add before content)',
        'default_prompt' => 'Please summarize the following article in English. Keep it concise but informative, highlighting the key points and main ideas.',
        'reading_speed' => 'Reading speed (characters per minute)',
        'reading_speed_help' => 'Used to estimate article reading time. Default: 400 characters per minute.',
        'outbound_proxy' => 'Outbound proxy (FreshRSS server)',
        'proxy_type' => 'Proxy type',
        'proxy_direct' => 'Direct connection',
        'proxy_http' => 'HTTP',
        'proxy_https' => 'HTTPS',
        'proxy_socks5' => 'SOCKS5',
        'proxy_socks5h' => 'SOCKS5H (remote DNS)',
        'proxy_host' => 'Proxy host',
        'proxy_port' => 'Proxy port',
        'proxy_username' => 'Proxy username (optional)',
        'proxy_password' => 'Proxy password (optional)',
        'proxy_password_saved' => 'A proxy password is saved. Leave this blank to keep it, or enter a new value to replace it.',
        'proxy_password_empty' => 'No proxy password is saved.',
        'proxy_help' => 'Direct connects from the FreshRSS server. SOCKS5H resolves the API host through the proxy.',
        'test_connection' => 'Test connection',
        'test_connection_running' => 'Testing…',
        'test_connection_success' => 'Connection successful.',
        'save' => 'Save',
        'openai' => 'OpenAI',
        'ollama' => 'Ollama',
        'gemini' => 'Gemini'
    ),
    'button' => array(
        'summarize' => 'AI Summary'
    ),
    'meta' => array(
        'word_count' => 'About %s characters',
        'reading_time' => '%s min read'
    ),
    'status' => array(
        'loading' => 'Loading...',
        'error' => 'Error',
        'request_failed' => 'Request Failed'
    )
);
