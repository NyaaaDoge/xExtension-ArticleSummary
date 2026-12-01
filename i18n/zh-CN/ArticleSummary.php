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
        'auto_daily_limit' => '每日自动总结请求上限',
        'auto_daily_limit_help' => '默认每个账号每天 100 次，所有订阅源共用，按 FreshRSS 时区在午夜重置。已发出的失败请求也计入；读取已有总结和手动请求不计入。请在各订阅源设置中单独开启自动总结。',
        'save' => '保存',
        'openai' => 'OpenAI',
        'ollama' => 'Ollama',
        'gemini' => 'Gemini'
    ),
    'button' => array(
        'summarize' => 'AI总结',
        'regenerate' => '重新生成总结'
    ),
    'meta' => array(
        'word_count' => '全文约 %s 字',
        'reading_time' => '阅读约 %s 分钟'
    ),
    'status' => array(
        'loading' => '加载中...',
        'error' => '错误',
        'request_failed' => '请求失败',
        'busy' => '已有总结请求正在生成，请稍后重试。',
        'daily_limit' => '已达到每日自动总结请求上限，仍可点击按钮手动生成总结。',
        'not_eligible' => '此文章已不满足该订阅源的自动总结条件，仍可手动生成总结。',
        'storage_failed' => '总结未能保存，之前已保存的总结会继续保留，请重试。'
    ),
    'automation' => array(
        'title' => 'AI 文章总结',
        'enabled' => '打开符合条件的文章时自动生成 AI 总结',
        'minimum' => '正文最少可见字符数',
        'minimum_help' => '0 表示不限制最低长度，不统计空白和 HTML 标签。历史文章同样适用；已有总结会持续复用，直到手动重新生成。',
        'warning' => '用量警告：开启后可能大量消耗 API 用量并产生较高费用。打开符合条件且没有已保存总结的文章时，正文会发送给已配置的 AI 服务商，并受到账号每日自动请求上限限制。',
        'loading' => '正在加载 AI 总结设置…',
        'load_failed' => 'AI 总结设置加载失败，已保存的 AI 设置不会改变。仍可保存其他订阅源设置，或重新打开面板重试。',
        'saving' => '正在保存 AI 总结设置…',
        'save_failed' => 'AI 总结设置保存失败，请重试。',
        'invalid' => '最少字符数必须是大于或等于 0 的整数。'
    )
);
