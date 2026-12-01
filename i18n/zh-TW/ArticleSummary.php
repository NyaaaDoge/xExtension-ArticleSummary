<?php
return array(
    'config' => array(
        'ai_provider' => '選擇AI提供商',
        'base_url' => '基礎URL (http(s)://oai.com/) 不需要\'v1\'',
        'api_key' => 'API密鑰',
        'api_key_saved' => '已儲存 API 金鑰（輸入框不會顯示金鑰內容）。留空並儲存設定可繼續使用；輸入新金鑰並儲存即可取代。',
        'api_key_empty' => '需要 API 金鑰的服務請在此輸入。已儲存的金鑰不會顯示在輸入框中；留空並儲存可保留現有金鑰，首次設定該服務時請輸入金鑰。',
        'outbound_proxy' => '外連代理（由 FreshRSS 伺服器連接 API）',
        'proxy_type' => '代理類型',
        'proxy_direct' => '直連',
        'proxy_http' => 'HTTP',
        'proxy_https' => 'HTTPS',
        'proxy_socks5' => 'SOCKS5',
        'proxy_socks5h' => 'SOCKS5H（透過代理解析網域）',
        'proxy_host' => '代理主機',
        'proxy_port' => '代理連接埠',
        'proxy_username' => '代理帳號（選填）',
        'proxy_password' => '代理密碼（選填）',
        'proxy_password_saved' => '已儲存代理密碼。留空可保留目前密碼，輸入新值後儲存即可取代。',
        'proxy_password_empty' => '尚未儲存代理密碼。',
        'proxy_help' => '選擇「直連」時由 FreshRSS 伺服器直接連線 API；SOCKS5H 會透過代理解析 API 網域。',
        'test_connection' => '測試連線',
        'test_connection_running' => '正在測試…',
        'test_connection_success' => '連線成功。',
        'model_name' => '模型名稱',
        'prompt' => '提示詞 (添加到內容前)',
        'default_prompt' => '請用中文繁體總結以下文章。保持簡潔但資訊豐富，突出關鍵點和主要思想。',
        'reading_speed' => '閱讀速度（字元/分鐘）',
        'reading_speed_help' => '用於估算文章閱讀時間。預設：400 字元/分鐘。',
        'auto_daily_limit' => '每日自動總結請求上限',
        'auto_daily_limit_help' => '預設每個帳號每天 100 次，所有訂閱源共用，依 FreshRSS 時區於午夜重設。已送出的失敗請求也計入；讀取已有總結和手動請求不計入。請在各訂閱源設定中單獨開啟自動總結。',
        'save' => '儲存',
        'openai' => 'OpenAI',
        'ollama' => 'Ollama',
        'gemini' => 'Gemini'
    ),
    'button' => array(
        'summarize' => 'AI總結',
        'regenerate' => '重新產生總結'
    ),
    'meta' => array(
        'word_count' => '全文約 %s 字',
        'reading_time' => '閱讀約 %s 分鐘'
    ),
    'status' => array(
        'loading' => '載入中...',
        'error' => '錯誤',
        'request_failed' => '請求失敗',
        'busy' => '已有總結請求正在產生，請稍後重試。',
        'daily_limit' => '已達到每日自動總結請求上限，仍可點擊按鈕手動產生總結。',
        'not_eligible' => '此文章已不符合該訂閱源的自動總結條件，仍可手動產生總結。',
        'storage_failed' => '總結無法儲存，先前已儲存的總結會繼續保留，請重試。'
    ),
    'automation' => array(
        'title' => 'AI 文章總結',
        'enabled' => '開啟符合條件的文章時自動產生 AI 總結',
        'minimum' => '正文最少可見字元數',
        'minimum_help' => '0 表示不限制最低長度，不計算空白和 HTML 標籤。歷史文章同樣適用；已有總結會持續重用，直到手動重新產生。',
        'warning' => '用量警告：開啟後可能大量消耗 API 用量並產生高額費用。開啟符合條件且沒有已儲存總結的文章時，正文會傳送給已設定的 AI 服務商，並受到帳號每日自動請求上限限制。',
        'loading' => '正在載入 AI 總結設定…',
        'load_failed' => 'AI 總結設定載入失敗，已儲存的 AI 設定不會改變。仍可儲存其他訂閱源設定，或重新開啟面板重試。',
        'saving' => '正在儲存 AI 總結設定…',
        'save_failed' => 'AI 總結設定儲存失敗，請重試。',
        'invalid' => '最少字元數必須是大於或等於 0 的整數。'
    )
);
