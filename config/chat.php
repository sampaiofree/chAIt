<?php

return [
    'enabled' => (bool) env('CHAIT_REALTIME_ENABLED', false),
    'page_size' => 200,
    'history_capture_enabled' => (bool) env('CHAT_HISTORY_CAPTURE_ENABLED', true),
    'history_sync_enabled' => (bool) env('CHAT_HISTORY_SYNC_ENABLED', true),
    'history_page_size' => (int) env('CHAT_HISTORY_PAGE_SIZE', 50),
    'history_sync_limit' => (int) env('CHAT_HISTORY_SYNC_LIMIT', 100),
    'history_sync_cooldown' => (int) env('CHAT_HISTORY_SYNC_COOLDOWN', 60),
    'history_sync_concurrency' => (int) env('CHAT_HISTORY_SYNC_CONCURRENCY', 1),
    'connection_check_interval' => (int) env('CHAT_CONNECTION_CHECK_INTERVAL', 300),
    'workspace_active_window' => (int) env('CHAT_WORKSPACE_ACTIVE_WINDOW', 900),
    'low_priority_concurrency' => (int) env('CHAT_LOW_PRIORITY_CONCURRENCY', 2),
    'preview_characters' => 200,
    'max_webhook_bytes' => 262144,
    'temporary_hours' => 24,
    'requests_per_second' => 8,
    'concurrent_requests' => 2,
    'workspace_limits' => ['inbound' => 2, 'outbound' => 2, 'automations' => 1, 'ai' => 1, 'media' => 1],
];
