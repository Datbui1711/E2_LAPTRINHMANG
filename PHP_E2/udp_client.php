<?php
/**
 * UDP Client - Windows Compatible with Better Timeout Handling
 *
 * Usage:
 *   php clients/udp_client.php
 *   php clients/udp_client.php localhost 7000
 *   php clients/udp_client.php --stress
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
$stress_test = false;
$host = 'localhost';
$port = 7000;

foreach ($argv as $i => $arg) {
    if ($i === 0) continue;

    if ($arg === '--stress' || $arg === '-s') {
        $stress_test = true;
    } elseif (is_numeric($arg)) {
        $port = intval($arg);
    } elseif ($arg !== '--stress' && $arg !== '-s') {
        $host = $arg;
    }
}

echo "=== UDP Client ===\n";
echo "Sending to {$host}:{$port}\n\n";

// Create socket
$socket = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
if ($socket === false) {
    die("ERROR: Cannot create socket: " . socket_strerror(socket_last_error()) . "\n");
}

// Set timeout (blocking + timeout, không dùng non‑blocking)
socket_set_option($socket, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 5, 'usec' => 0]);
socket_set_option($socket, SOL_SOCKET, SO_SNDTIMEO, ['sec' => 5, 'usec' => 0]);

if ($stress_test) {
    // ==================== STRESS TEST MODE ====================
    echo "Stress test mode: Sending 1000 packets...\n";
    echo "This may take a while...\n\n";

    $start = microtime(true);
    $sent = 0;
    $received = 0;
    $errors = 0;
    $latencies = [];

    for ($i = 1; $i <= 1000; $i++) {
        $message = "Packet #{$i}";

        // Send
        $send_time = microtime(true);
        $bytes = @socket_sendto($socket, $message, strlen($message), 0, $host, $port);

        if ($bytes === false) {
            $errors++;
            continue;
        }

        $sent++;

        // Receive with timeout (blocking)
        $buffer = '';
        $from = '';
        $port_from = 0;

        $bytes = @socket_recvfrom($socket, $buffer, 1024, 0, $from, $port_from);

        if ($bytes !== false && $bytes > 0) {
            $received++;
            $latency = (microtime(true) - $send_time) * 1000;
            $latencies[] = $latency;
        }

        // Progress every 100 packets
        if ($i % 100 == 0) {
            echo "Progress: {$i}/1000 | Sent: {$sent}, Received: {$received}, Errors: {$errors}\n";
        }

        usleep(5000); // 5ms delay
    }

    $duration = microtime(true) - $start;
    $pps = $sent / $duration;

    echo "\n=== Stress Test Results ===\n";
    echo "Packets sent: {$sent}\n";
    echo "Packets received: {$received}\n";
    echo "Errors: {$errors}\n";

    if ($sent > 0) {
        $loss = (($sent - $received) / $sent * 100);
        echo "Packet loss: " . round($loss, 2) . "%\n";
    }

    echo "Duration: " . round($duration, 2) . " seconds\n";
    echo "Throughput: " . round($pps, 2) . " packets/sec\n";

    if (!empty($latencies)) {
        sort($latencies);
        $avg = array_sum($latencies) / count($latencies);
        $min = $latencies[0];
        $max = $latencies[count($latencies) - 1];
        $p50 = $latencies[intval(count($latencies) * 0.5)];
        $p95 = $latencies[intval(count($latencies) * 0.95)];

        echo "\nLatency:\n";
        echo "  Min: " . round($min, 2) . " ms\n";
        echo "  Avg: " . round($avg, 2) . " ms\n";
        echo "  P50: " . round($p50, 2) . " ms\n";
        echo "  P95: " . round($p95, 2) . " ms\n";
        echo "  Max: " . round($max, 2) . " ms\n";
    }

} else {
    // ==================== INTERACTIVE MODE ====================
    echo "Commands:\n";
    echo "  PING - Test latency\n";
    echo "  STATS - Get your stats\n";
    echo "  TIME - Get server time\n";
    echo "  HELP - Show help\n";
    echo "  quit - Exit\n\n";

    // Check if server is reachable
    echo "Testing connection...\n";
    $test_bytes = @socket_sendto($socket, "PING", 4, 0, $host, $port);
    if ($test_bytes === false) {
        echo "WARNING: Cannot send to server. Is it running?\n";
        echo "Start server with: php servers/03_udp_optimized_server.php\n\n";
    } else {
        echo "Connection OK!\n\n";
    }

    while (true) {
        echo "> ";
        $input = trim(fgets(STDIN));

        if ($input === 'quit' || $input === 'exit' || $input === 'q') {
            echo "Goodbye!\n";
            break;
        }

        if (empty($input)) {
            continue;
        }

        // Send message
        $start_time = microtime(true);
        $bytes = @socket_sendto($socket, $input, strlen($input), 0, $host, $port);

        if ($bytes === false) {
            $error = socket_last_error($socket);
            echo "ERROR: Cannot send: " . socket_strerror($error) . "\n";
            @socket_clear_error($socket);
            continue;
        }

        echo "Sent {$bytes} bytes\n";

        // Wait for response with retry (blocking + timeout)
        $buffer = '';
        $from = '';
        $port_from = 0;
        $received = false;

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $bytes = @socket_recvfrom($socket, $buffer, 65536, 0, $from, $port_from);

            if ($bytes !== false && $bytes > 0) {
                $received = true;
                break;
            }

            if ($attempt < 3) {
                echo "Waiting" . str_repeat(".", $attempt) . "\n";
            }
        }

        if ($received) {
            $latency = (microtime(true) - $start_time) * 1000;

            echo "Response from {$from}:{$port_from} ({$bytes} bytes, " . round($latency, 2) . " ms):\n";
            echo $buffer;

            if (substr($buffer, -1) !== "\n") {
                echo "\n";
            }
        } else {
            $error = socket_last_error($socket);
            echo "ERROR: Timeout waiting for response (error code: {$error})\n";
            echo "Server might be down or not reachable.\n";
            @socket_clear_error($socket);
        }

        echo "\n";
    }
}

// Cleanup
@socket_close($socket);
echo "\nConnection closed.\n";
