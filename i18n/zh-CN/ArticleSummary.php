<?php
return array(
    'config' => array(
        'ai_provider' => '选择AI提供商',
        'base_url' => '基础URL (http(s)://oai.com/) 不需要\'v1\'',
        'api_key' => 'API密钥',
        'api_key_saved' => '已保存 API 密钥（输入框不会显示密钥内容）。留空并保存设置可继续使用；输入新密钥并保存即可替换。',
        'api_key_empty' => '需要 API 密钥的服务请在此输入。已保存的密钥不会显示在输入框中；留空并保存可保留现有密钥，首次配置该服务时请输入密钥。',
        'outbound_proxy' => '出站代理（由 FreshRSS 服务器连接 API）',
        'proxy_type' => '代理类型',
        'proxy_direct' => '直连',
        'proxy_http' => 'HTTP',
        'proxy_https' => 'HTTPS',
        'proxy_socks5' => 'SOCKS5',
        'proxy_socks5h' => 'SOCKS5H（通过代理解析域名）',
        'proxy_host' => '代理主机',
        'proxy_port' => '代理端口',
        'proxy_username' => '代理用户名（可选）',
        'proxy_password' => '代理密码（可选）',
        'proxy_password_saved' => '已保存代理密码。留空可保留当前密码，输入新值后保存即可替换。',
        'proxy_password_empty' => '尚未保存代理密码。',
        'proxy_help' => '选择“直连”时由 FreshRSS 服务器直接访问 API；SOCKS5H 会通过代理解析 API 域名。',
        'test_connection' => '测试连接',
        'test_connection_running' => '正在测试…',
        'test_connection_success' => '连接成功。',
        'model_name' => '模型名称',
        'prompt' => '提示词 (添加到内容前)',
        'default_prompt' => '请用中文总结以下文章。保持简洁但信息丰富，突出关键点和主要思想。',
        'reading_speed' => '阅读速度（字符/分钟）',
        'reading_speed_help' => '用于估算文章阅读时间。默认：400 字符/分钟。',
        'save' => '保存',
        'openai' => 'OpenAI',
        'ollama' => 'Ollama',
        'gemini' => 'Gemini'
    ),
    'button' => array(
        'summarize' => 'AI总结'
    ),
    'meta' => array(
        'word_count' => '全文约 %s 字',
        'reading_time' => '阅读约 %s 分钟'
    ),
    'status' => array(
        'loading' => '加载中...',
        'error' => '错误',
        'request_failed' => '请求失败'
    )
);
