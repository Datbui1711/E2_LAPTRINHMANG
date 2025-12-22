<?php
/**
 * Chat Client - Optimized for Windows
 * Usage: php clients/chat_client.php [username] [host] [port]
 */

// Define constants cho Windows
if (!defined('MSG_DONTWAIT')) {
    define('MSG_DONTWAIT', 0x40);
}

if (!defined('SOCKET_EAGAIN')) {
    define('SOCKET_EAGAIN', 11);
    define('SOCKET_EWOULDBLOCK', 11);
}

// Parse arguments
$username = $argv[1] ?? null;
$host = $argv[2] ?? 'localhost';
$port = $argv[3] ?? 9000;

// Nếu không có username, hỏi
if (empty($username)) {
    echo "Enter your username: ";
    $username = trim(fgets(STDIN));
    
    if (empty($username)) {
        die("ERROR: Username is required\n");
    }
}

echo "=== Chat Client ===\n";
echo "Username: {$username}\n";
echo "Connecting to {$host}:{$port}...\n";

// Tạo socket
$socket = @socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
if ($socket === false) {
    die("ERROR: Cannot create socket: " . socket_strerror(socket_last_error()) . "\n");
}

// Set timeout cho connect
socket_set_option($socket, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 5, 'usec' => 0]);
socket_set_option($socket, SOL_SOCKET, SO_SNDTIMEO, ['sec' => 5, 'usec' => 0]);

// Connect
if (!@socket_connect($socket, $host, $port)) {
    $error = socket_strerror(socket_last_error($socket));
    die("ERROR: Cannot connect: {$error}\n\nMake sure server is running:\n  php servers/02_chat_server.php\n");
}

echo "Connected!\n\n";

// Set non-blocking
socket_set_nonblock($socket);

// Đợi welcome message
echo "Waiting for server...\n";
usleep(300000); // 300ms

$welcome = '';
for ($i = 0; $i < 5; $i++) {
    $temp = '';
    $bytes = @socket_recv($socket, $temp, 2048, 0);
    if ($bytes > 0) {
        $welcome .= $temp;
    }
    usleep(100000);
}

if (!empty($welcome)) {
    echo $welcome;
}

// Gửi username
echo "\nSending username: {$username}\n";
$message = $username . "\n";
$sent = @socket_send($socket, $message, strlen($message), 0);

if ($sent === false) {
    die("ERROR: Cannot send username: " . socket_strerror(socket_last_error($socket)) . "\n");
}

// Đợi confirmation
usleep(300000);

$confirm = '';
for ($i = 0; $i < 5; $i++) {
    $temp = '';
    $bytes = @socket_recv($socket, $temp, 2048, 0);
    if ($bytes > 0) {
        $confirm .= $temp;
    }
    usleep(100000);
}

if (!empty($confirm)) {
    echo $confirm;
}

echo "\n" . str_repeat("=", 50) . "\n";
echo "Chat is ready! Type your messages below.\n";
echo "Commands: /list, /quit, /help\n";
echo str_repeat("=", 50) . "\n\n";

// Main chat loop
$running = true;
$last_prompt = false;

while ($running) {
    // Đọc messages từ server
    $temp  = '';
    $bytes = @socket_recv($socket, $temp, 4096, 0);

    if ($bytes === false) {
        $error = socket_last_error($socket);

        // Không có dữ liệu mới: tiếp tục, KHÔNG ngắt kết nối
        if ($error === SOCKET_EAGAIN || $error === SOCKET_EWOULDBLOCK || $error === 0) {
            socket_clear_error($socket);
            $bytes = 0; // xử lý như không có data
        } else {
            echo "\n[DISCONNECTED] Error {$error}: " . socket_strerror($error) . "\n";
            @socket_clear_error($socket);
            $running = false;
            break;
        }
    } elseif ($bytes === 0) {
        echo "\n[DISCONNECTED] Connection closed by server\n";
        $running = false;
        break;
    }

    if ($bytes > 0) {
        // Xóa prompt cũ nếu có
        if ($last_prompt) {
            echo "\r" . str_repeat(" ", 60) . "\r";
            $last_prompt = false;
        }

        echo $temp;
        flush();
    }

    // Check input từ user (non-blocking)
    $read   = [STDIN];
    $write  = null;
    $except = null;

    if (@stream_select($read, $write, $except, 0, 50000) > 0) {
        $input = trim(fgets(STDIN));

        if (!empty($input)) {
            // Check quit
            if (strtolower($input) === 'quit' || $input === '/quit' || $input === '/q') {
                echo "Disconnecting...\n";
                @socket_send($socket, "/quit\n", 6, 0);
                usleep(200000);
                $running = false;
                break;
            }

            // Send message
            $message = $input . "\n";
            $sent = @socket_send($socket, $message, strlen($message), 0);

            if ($sent === false) {
                echo "[ERROR] Cannot send message\n";
                break;
            }
        }

        $last_prompt = false;
    }

    // Small delay
    usleep(50000); // 50ms
}

// Cleanup
@socket_close($socket);
echo "\n=== Disconnected ===\n";