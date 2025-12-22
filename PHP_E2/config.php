<?php
/**
 * File cấu hình chung cho tất cả servers
 * Configuration file for all servers
 * 
 * FIXED VERSION - Sửa lỗi type hint & Windows compatibility
 * 
 * @author Your Name
 * @date 2025-12-21
 */

// Timezone
date_default_timezone_set('Asia/Ho_Chi_Minh');

// Error reporting
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Server configurations
define('CONFIG', [
    // TCP Echo Server
    'TCP_ECHO' => [
        'host' => '127.0.0.1',      // Changed from 0.0.0.0 for Windows compatibility
        'port' => 8000,
        'timeout' => 5,             // seconds
        'max_connections' => 100,
        'buffer_size' => 4096,
    ],
    
    // Chat Server
    'CHAT' => [
        'host' => '127.0.0.1',      // Changed from 0.0.0.0 for Windows compatibility
        'port' => 9000,
        'timeout' => 0,             // non-blocking
        'max_connections' => 50,
        'buffer_size' => 2048,
    ],
    
    // UDP Server
    'UDP' => [
        'host' => '127.0.0.1',      // Changed from 0.0.0.0 for Windows compatibility
        'port' => 7000,
        'buffer_size' => 65536,
        'send_buffer' => 262144,    // 256KB
        'recv_buffer' => 524288,    // 512KB
        'mtu' => 1400,              // Tránh fragmentation
    ],
    
    // HTTP Server
    'HTTP' => [
        'host' => '127.0.0.1',      // Changed from 0.0.0.0 for Windows compatibility
        'port' => 8080,
        'timeout' => 10,
        'max_connections' => 200,
        'document_root' => __DIR__ . '/public',
    ],
    
    // Logging
    'LOG' => [
        'enabled' => true,
        'level' => 'INFO',          // DEBUG, INFO, WARNING, ERROR
        'file' => __DIR__ . '/logs/server.log',
        'console' => true,
    ],
]);

/**
 * Helper function để lấy config
 * @param string $key Config key (e.g., 'TCP_ECHO.host')
 * @return mixed|null Config value or null if not found
 */
function get_config(string $key): mixed {
    $keys = explode('.', $key);
    $value = CONFIG;
    
    foreach ($keys as $k) {
        // Fixed: Check if $value is array before accessing it
        if (!is_array($value) || !isset($value[$k])) {
            return null;
        }
        $value = $value[$k];
    }
    
    return $value;
}

// Tạo thư mục logs nếu chưa có
$logFile = get_config('LOG.file');
if (is_string($logFile)) {
    $logDir = dirname($logFile);
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0755, true);
    }
}