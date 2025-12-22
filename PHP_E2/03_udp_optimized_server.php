<?php
/**
 * UDP Server - Windows Compatible with Debug Logs
 */

if (!defined('SIGINT')) define('SIGINT', 2);
if (!defined('SIGTERM')) define('SIGTERM', 15);
if (!defined('MSG_DONTWAIT')) define('MSG_DONTWAIT', 0x40);
if (!defined('SOCKET_EAGAIN')) define('SOCKET_EAGAIN', 11);
if (!defined('SOCKET_EWOULDBLOCK')) define('SOCKET_EWOULDBLOCK', 11);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/ServerLogger.php';

class UDPOptimizedServer {
    private $socket;
    private $logger;
    private $config;
    private $running = false;   // cờ điều khiển vòng lặp
    private $stats = [
        'packets_received' => 0,
        'packets_sent' => 0,
        'bytes_received' => 0,
        'bytes_sent' => 0,
        'errors' => 0,
        'fragmented_packets' => 0,
        'unique_clients' => [],
    ];
    private $batch = [];
    private $batch_size = 50;

    public function __construct() {
        $this->config = get_config('UDP');
        $this->logger = new ServerLogger(
            ServerLogger::INFO,
            get_config('LOG.file'),
            get_config('LOG.console')
        );
    }

    public function start() {
        $this->logger->info("=== UDP Optimized Server ===");
        $this->logger->info("Starting server...");

        // Create socket
        $this->socket = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        if ($this->socket === false) {
            $this->logger->error("Cannot create socket", [
                'error' => socket_strerror(socket_last_error())
            ]);
            return;
        }

        // Socket options
        @socket_set_option($this->socket, SOL_SOCKET, SO_REUSEADDR, 1);
        @socket_set_option($this->socket, SOL_SOCKET, SO_SNDBUF, $this->config['send_buffer']);
        @socket_set_option($this->socket, SOL_SOCKET, SO_RCVBUF, $this->config['recv_buffer']);
        @socket_set_option($this->socket, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 1, 'usec' => 0]);
        @socket_set_option($this->socket, SOL_SOCKET, SO_SNDTIMEO, ['sec' => 1, 'usec' => 0]);

        // Bind
        if (!@socket_bind($this->socket, $this->config['host'], $this->config['port'])) {
            $this->logger->error("Cannot bind", [
                'error' => socket_strerror(socket_last_error($this->socket))
            ]);
            return;
        }

        $this->logger->info("Server started", [
            'host' => $this->config['host'],
            'port' => $this->config['port'],
            'send_buffer' => $this->formatBytes($this->config['send_buffer']),
            'recv_buffer' => $this->formatBytes($this->config['recv_buffer']),
            'mtu' => $this->config['mtu'] . ' bytes',
        ]);

        $this->logger->info("Waiting for UDP packets...\n");

        // Signal handler
        if (function_exists('pcntl_signal')) {
            @pcntl_signal(SIGINT,  [$this, 'shutdown']);
            @pcntl_signal(SIGTERM, [$this, 'shutdown']);
        }

        $this->running = true;
        $this->eventLoop();
    }

    private function eventLoop() {
        $last_stats_time = time();
        $loop_count = 0;

        while ($this->running) {
            if (function_exists('pcntl_signal_dispatch')) {
                @pcntl_signal_dispatch();
            }

            $loop_count++;
            $batch_count = 0;

            try {
                $batch_count = $this->processBatch();

                if ($batch_count > 0) {
                    echo "\n[DEBUG] Processed " . $batch_count . " packets\n";
                }
            } catch (Exception $e) {
                echo "\n[ERROR] " . $e->getMessage() . "\n";
                $this->logger->error("Batch error", ['msg' => $e->getMessage()]);
                usleep(10000);
            }

            if ($batch_count === 0) {
                usleep(1000);
            }

            if (time() - $last_stats_time >= 10) {
                $this->printStats($loop_count);
                $last_stats_time = time();
                $loop_count = 0;
            }
        }
    }

    private function processBatch() {
        $processed = 0;

        // Dùng select để kiểm tra có dữ liệu
        $read = [$this->socket];
        $write = null;
        $except = null;

        $changed = @socket_select($read, $write, $except, 0, 1000); // 1ms
        if ($changed === false || $changed === 0) {
            return 0;
        }

        for ($i = 0; $i < $this->batch_size; $i++) {
            $from = '';
            $port = 0;
            $buffer = '';

            $bytes = @socket_recvfrom(
                $this->socket,
                $buffer,
                $this->config['buffer_size'],
                0,
                $from,
                $port
            );

            if ($bytes === false) {
                $error = socket_last_error($this->socket);

                if ($error === SOCKET_EAGAIN || $error === SOCKET_EWOULDBLOCK || $error === 0) {
                    @socket_clear_error($this->socket);
                    break;
                }

                echo "\n[DEBUG] Error: " . $error . " - " . socket_strerror($error) . "\n";

                $this->stats['errors']++;
                @socket_clear_error($this->socket);
                break;
            }

            if ($bytes === 0) {
                break;
            }

            echo "\n[DEBUG] RX: " . $bytes . " bytes from " . $from . ":" . $port . "\n";
            echo "[DEBUG] Data: " . substr($buffer, 0, 50) . "\n";

            $this->batch[] = [
                'data' => $buffer,
                'from' => $from,
                'port' => $port,
                'size' => $bytes,
                'time' => microtime(true),
            ];

            $processed++;
        }

        foreach ($this->batch as $packet) {
            try {
                $this->handlePacket($packet);
            } catch (Exception $e) {
                echo "\n[ERROR] " . $e->getMessage() . "\n";
                $this->logger->error("Packet error", ['msg' => $e->getMessage()]);
            }
        }

        $this->batch = [];
        return $processed;
    }

    private function handlePacket($packet) {
        $peer = $packet['from'] . ':' . $packet['port'];

        echo "\n[HANDLE] Processing from " . $peer . "\n";

        $this->stats['packets_received']++;
        $this->stats['bytes_received'] += $packet['size'];

        if (!isset($this->stats['unique_clients'][$peer])) {
            $this->stats['unique_clients'][$peer] = [
                'first_seen' => time(),
                'packets' => 0,
            ];
            echo "[HANDLE] NEW CLIENT: " . $peer . "\n";
            $this->logger->info("New client", ['peer' => $peer]);
        }
        $this->stats['unique_clients'][$peer]['packets']++;

        if ($packet['size'] > $this->config['mtu']) {
            $this->stats['fragmented_packets']++;
        }

        $response = $this->processPacketData($packet['data'], $peer);

        echo "[HANDLE] Response: " . strlen($response) . " bytes\n";

        if (strlen($response) <= $this->config['mtu']) {
            $result = $this->sendResponse($response, $packet['from'], $packet['port']);
            echo "[HANDLE] Send: " . ($result ? 'OK' : 'FAIL') . "\n";
        } else {
            $this->sendChunked($response, $packet['from'], $packet['port']);
        }
    }

    private function processPacketData($data, $peer) {
        $data = trim($data);
        if (empty($data)) return "ERROR: Empty\n";

        $cmd = strtoupper($data);

        echo "[PROCESS] Command: " . $cmd . "\n";

        switch ($cmd) {
            case 'STATS':
                return $this->getStatsForClient($peer);
            case 'PING':
                return "PONG " . microtime(true) . "\n";
            case 'TIME':
                return "TIME: " . date('Y-m-d H:i:s') . "\n";
            case 'HELP':
                return "Commands: PING, TIME, STATS, HELP\n";
            default:
                return "[" . date('H:i:s') . "] ECHO: " . $data . "\n";
        }
    }

    private function sendResponse($data, $to, $port) {
        $len = strlen($data);
        echo "[SEND] Sending " . $len . " bytes to " . $to . ":" . $port . "\n";

        $bytes = @socket_sendto($this->socket, $data, $len, 0, $to, $port);

        if ($bytes === false) {
            $error = socket_last_error($this->socket);
            echo "[SEND] FAILED: " . socket_strerror($error) . "\n";

            $this->stats['errors']++;
            @socket_clear_error($this->socket);
            return false;
        }

        echo "[SEND] SUCCESS: " . $bytes . " bytes\n";

        $this->stats['packets_sent']++;
        $this->stats['bytes_sent'] += $bytes;
        return true;
    }

    private function sendChunked($data, $to, $port) {
        $chunk_size = $this->config['mtu'] - 100;
        $chunks = str_split($data, $chunk_size);
        $total = count($chunks);

        foreach ($chunks as $index => $chunk) {
            $header = sprintf("[%d/%d] ", $index + 1, $total);
            $this->sendResponse($header . $chunk, $to, $port);
            usleep(100);
        }
    }

    private function getStatsForClient($peer) {
        $client = $this->stats['unique_clients'][$peer] ?? null;
        if (!$client) return "No stats\n";

        $uptime = time() - $client['first_seen'];

        $r  = "=== Your Stats ===\n";
        $r .= "Packets: " . $client['packets'] . "\n";
        $r .= "Uptime: " . $uptime . "s\n";
        $r .= "\n=== Server Stats ===\n";
        $r .= "RX: " . $this->stats['packets_received'] . "\n";
        $r .= "TX: " . $this->stats['packets_sent'] . "\n";
        $r .= "Clients: " . count($this->stats['unique_clients']) . "\n";
        $r .= "Errors: " . $this->stats['errors'] . "\n";
        return $r;
    }

    private function printStats($loops) {
        $loss = 0;
        if ($this->stats['packets_received'] > 0) {
            $loss = ($this->stats['errors'] / $this->stats['packets_received']) * 100;
        }

        $this->logger->info("=== Stats ===", [
            'rx' => $this->stats['packets_received'],
            'tx' => $this->stats['packets_sent'],
            'rx_bytes' => $this->formatBytes($this->stats['bytes_received']),
            'tx_bytes' => $this->formatBytes($this->stats['bytes_sent']),
            'clients' => count($this->stats['unique_clients']),
            'errors' => $this->stats['errors'],
            'loss' => number_format($loss, 2) . '%',
            'loops' => $loops,
        ]);
    }

    private function formatBytes($bytes) {
        if ($bytes < 1024) return $bytes . ' B';
        if ($bytes < 1048576) return round($bytes / 1024, 2) . ' KB';
        return round($bytes / 1048576, 2) . ' MB';
    }

    public function shutdown() {
        $this->logger->info("\n=== Shutdown ===");
        $this->printStats(0);

        if ($this->socket !== false && $this->socket !== null) {
            @socket_close($this->socket);
        }

        $this->logger->info("Stopped");
        $this->running = false;   // cho eventLoop thoát
    }
}

try {
    $server = new UDPOptimizedServer();
    $server->start();
} catch (Exception $e) {
    echo "[FATAL] " . $e->getMessage() . "\n";
    echo $e->getTraceAsString() . "\n";
}
