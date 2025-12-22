<?php
/**
 * TCP Client để test TCP Echo Server
 *
 * Usage:
 *   php clients/tcp_client.php
 *   php clients/tcp_client.php localhost 8000
 *   php clients/tcp_client.php --interactive
 *   php clients/tcp_client.php localhost 8000 --interactive
 */

// Parse arguments đúng cách
$interactive = false;
$host = 'localhost';
$port = 8000;
$message = null;

// Xử lý arguments
foreach ($argv as $i => $arg) {
    if ($i === 0) continue; // Skip script name

    if ($arg === '--interactive' || $arg === '-i') {
        $interactive = true;
    } elseif (is_numeric($arg)) {
        $port = intval($arg);
    } elseif (strpos($arg, '.') !== false || strpos($arg, ':') !== false || $arg === 'localhost') {
        $host = $arg;
    } else {
        $message = $arg;
    }
}

echo "=== TCP Echo Client ===\n";
echo "Connecting to {$host}:{$port}...\n";

// Tạo TCP connection
$socket = @stream_socket_client(
    "tcp://{$host}:{$port}",
    $errno,
    $errstr,
    5  // 5 second timeout
);

if (!$socket) {
    echo "\nERROR: Cannot connect to server\n";
    echo "Error: {$errstr} ({$errno})\n\n";
    echo "Troubleshooting:\n";
    echo "1. Make sure server is running:\n";
    echo "   php servers/01_tcp_echo_server.php\n\n";
    echo "2. Check if port is correct (default: 8000)\n\n";
    echo "3. Try: netstat -an | findstr :8000\n";
    exit(1);
}

echo "Connected!\n\n";

// Đọc welcome message
$welcome = fread($socket, 1024);
echo $welcome;

// Interactive mode: chat nhiều lần
if ($interactive) {
    echo "Interactive mode. Type 'quit' to exit.\n";
    echo "Commands: quit, exit\n\n";

    while (true) {
        echo "> ";
        $input = trim(fgets(STDIN));

        if ($input === 'quit' || $input === 'exit' || $input === 'q') {
            echo "Bye!\n";
            break;
        }

        if ($input === '') {
            continue;
        }

        // Send message
        $bytes = fwrite($socket, $input . "\n");
        if ($bytes === false) {
            echo "ERROR: Cannot send message\n";
            break;
        }

        // Read response
        $response = fread($socket, 4096);
        if ($response === false) {
            echo "ERROR: Cannot read response\n";
            break;
        }

        echo $response;
    }
} else {
    // Single message mode nhưng hỏi user nhập message
    if ($message === null) {
        echo "Nhập message muốn gửi (Enter = dùng mặc định): ";
        $input = trim(fgets(STDIN));

        if ($input === '') {
            $message = "Hello from PHP client on Windows!";
        } else {
            $message = $input;
        }
    }

    echo "Sending: {$message}\n";
    fwrite($socket, $message . "\n");

    // Read response
    $response = fread($socket, 1024);
    echo "Received: {$response}";
}

fclose($socket);
echo "\nConnection closed.\n";
