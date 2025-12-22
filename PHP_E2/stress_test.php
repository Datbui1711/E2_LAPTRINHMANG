<?php
/**
 * Benchmark và Stress Test cho các servers
 * FIXED VERSION - Khắc phục lỗi pcntl warnings
 * 
 * Note: pcntl không có trên Windows, TCP test sẽ bị giới hạn
 */

class StressTest {
    private $results = [];
    private $has_pcntl = false;
    
    public function __construct() {
        echo "=== Server Stress Test & Benchmark ===\n\n";
        
        // Check pcntl availability
        $this->has_pcntl = function_exists('pcntl_fork') && function_exists('pcntl_waitpid');
        
        if (!$this->has_pcntl) {
            echo "WARNING: pcntl extension not available (Windows?)\n";
            echo "TCP concurrent test will be limited.\n\n";
        }
    }
    
    /**
     * Test TCP Echo Server
     */
    public function testTCPServer($host = 'localhost', $port = 8000) {
        echo "Testing TCP Echo Server ({$host}:{$port})...\n";
        
        if (!$this->has_pcntl) {
            $this->testTCPServerSimple($host, $port);
            return;
        }
        
        $num_clients = 50;
        $messages_per_client = 20;
        
        echo "Configuration:\n";
        echo "  - Concurrent clients: {$num_clients}\n";
        echo "  - Messages per client: {$messages_per_client}\n";
        echo "  - Total messages: " . ($num_clients * $messages_per_client) . "\n\n";
        
        $start_time = microtime(true);
        $pids = [];
        $temp_files = [];
        
        // Spawn multiple client processes (với check function_exists)
        for ($i = 0; $i < $num_clients; $i++) {
            $temp_file = tempnam(sys_get_temp_dir(), 'tcp_bench_');
            $temp_files[] = $temp_file;
            
            // FIX: Check nếu function tồn tại
            if (!function_exists('pcntl_fork')) {
                break;
            }
            
            $pid = pcntl_fork();
            
            if ($pid == -1) {
                die("ERROR: Cannot fork process\n");
            } elseif ($pid == 0) {
                // Child process
                $this->tcpClientWorker($i, $host, $port, $messages_per_client, $temp_file);
                exit(0);
            } else {
                // Parent process
                $pids[] = $pid;
            }
        }
        
        // Wait for all children (với check function_exists)
        if (function_exists('pcntl_waitpid')) {
            foreach ($pids as $pid) {
                $status = 0;
                pcntl_waitpid($pid, $status);
            }
        }
        
        $duration = microtime(true) - $start_time;
        
        // Collect results
        $total_messages = 0;
        $total_bytes = 0;
        $total_errors = 0;
        $latencies = [];
        
        foreach ($temp_files as $file) {
            if (file_exists($file)) {
                $data = json_decode(file_get_contents($file), true);
                if ($data) {
                    $total_messages += $data['messages'];
                    $total_bytes += $data['bytes'];
                    $total_errors += $data['errors'];
                    $latencies = array_merge($latencies, $data['latencies']);
                }
                @unlink($file);
            }
        }
        
        // Calculate statistics
        if (empty($latencies)) {
            echo "ERROR: No data collected\n";
            return;
        }
        
        sort($latencies);
        $avg_latency = array_sum($latencies) / count($latencies);
        $p50_latency = $latencies[intval(count($latencies) * 0.5)];
        $p95_latency = $latencies[intval(count($latencies) * 0.95)];
        $p99_latency = $latencies[intval(count($latencies) * 0.99)];
        
        $throughput = $total_messages / $duration;
        $bandwidth = $total_bytes / $duration / 1024;
        
        // Display results
        echo "\n=== TCP Server Results ===\n";
        echo "Duration: " . round($duration, 2) . " seconds\n";
        echo "Total messages: {$total_messages}\n";
        echo "Total bytes: " . $this->formatBytes($total_bytes) . "\n";
        echo "Errors: {$total_errors}\n";
        echo "Throughput: " . round($throughput, 2) . " messages/sec\n";
        echo "Bandwidth: " . round($bandwidth, 2) . " KB/s\n";
        echo "\nLatency (ms):\n";
        echo "  Average: " . round($avg_latency, 2) . "\n";
        echo "  P50: " . round($p50_latency, 2) . "\n";
        echo "  P95: " . round($p95_latency, 2) . "\n";
        echo "  P99: " . round($p99_latency, 2) . "\n";
        
        $this->results['tcp'] = [
            'duration' => $duration,
            'messages' => $total_messages,
            'throughput' => $throughput,
            'avg_latency' => $avg_latency,
            'p99_latency' => $p99_latency,
        ];
    }
    
    /**
     * Simple TCP test without pcntl (cho Windows)
     */
    private function testTCPServerSimple($host, $port) {
        echo "Simple mode (no concurrency)\n";
        echo "Testing with sequential requests...\n\n";
        
        $num_messages = 100;
        $latencies = [];
        $total_bytes = 0;
        $errors = 0;
        
        $start_time = microtime(true);
        
        for ($i = 0; $i < $num_messages; $i++) {
            $socket = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 2);
            
            if (!$socket) {
                $errors++;
                continue;
            }
            
            fread($socket, 1024); // Welcome
            
            $message = "Test message {$i}";
            $start = microtime(true);
            
            fwrite($socket, $message . "\n");
            $response = fread($socket, 1024);
            
            $latency = (microtime(true) - $start) * 1000;
            $latencies[] = $latency;
            $total_bytes += strlen($response);
            
            fclose($socket);
            
            if ($i % 10 == 0) {
                echo "Progress: {$i}/{$num_messages}\n";
            }
        }
        
        $duration = microtime(true) - $start_time;
        
        if (empty($latencies)) {
            echo "ERROR: No successful requests\n";
            return;
        }
        
        sort($latencies);
        $avg_latency = array_sum($latencies) / count($latencies);
        $throughput = count($latencies) / $duration;
        
        echo "\n=== TCP Server Results (Simple Mode) ===\n";
        echo "Duration: " . round($duration, 2) . " seconds\n";
        echo "Successful: " . count($latencies) . "\n";
        echo "Errors: {$errors}\n";
        echo "Throughput: " . round($throughput, 2) . " requests/sec\n";
        echo "Avg Latency: " . round($avg_latency, 2) . " ms\n";
        
        $this->results['tcp'] = [
            'duration' => $duration,
            'messages' => count($latencies),
            'throughput' => $throughput,
            'avg_latency' => $avg_latency,
        ];
    }
    
    /**
     * TCP Client worker
     */
    private function tcpClientWorker($id, $host, $port, $num_messages, $result_file) {
        $socket = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 5);
        
        if (!$socket) {
            file_put_contents($result_file, json_encode([
                'messages' => 0,
                'bytes' => 0,
                'errors' => 1,
                'latencies' => [],
            ]));
            return;
        }
        
        fread($socket, 1024);
        
        $stats = [
            'messages' => 0,
            'bytes' => 0,
            'errors' => 0,
            'latencies' => [],
        ];
        
        for ($i = 0; $i < $num_messages; $i++) {
            $message = "Client {$id} - Message {$i}";
            
            $start = microtime(true);
            
            $sent = fwrite($socket, $message . "\n");
            if ($sent === false) {
                $stats['errors']++;
                continue;
            }
            
            $response = fread($socket, 1024);
            if ($response === false) {
                $stats['errors']++;
                continue;
            }
            
            $latency = (microtime(true) - $start) * 1000;
            
            $stats['messages']++;
            $stats['bytes'] += strlen($response);
            $stats['latencies'][] = $latency;
            
            usleep(10000);
        }
        
        fclose($socket);
        file_put_contents($result_file, json_encode($stats));
    }
    
    /**
     * Test UDP Server
     */
    public function testUDPServer($host = 'localhost', $port = 7000) {
        echo "\nTesting UDP Server ({$host}:{$port})...\n";
        
        $num_packets = 1000;
        $packet_size = 512;
        
        echo "Configuration:\n";
        echo "  - Total packets: {$num_packets}\n";
        echo "  - Packet size: {$packet_size} bytes\n\n";
        
        $socket = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        socket_set_option($socket, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 1, 'usec' => 0]);
        
        $start_time = microtime(true);
        
        $sent = 0;
        $received = 0;
        $total_bytes_sent = 0;
        $total_bytes_received = 0;
        $latencies = [];
        
        for ($i = 0; $i < $num_packets; $i++) {
            $message = str_pad("Packet {$i}", $packet_size, 'X');
            
            $start = microtime(true);
            
            $bytes = socket_sendto($socket, $message, strlen($message), 0, $host, $port);
            if ($bytes !== false) {
                $sent++;
                $total_bytes_sent += $bytes;
            }
            
            $buffer = '';
            $from = '';
            $port_from = 0;
            $bytes = @socket_recvfrom($socket, $buffer, 65536, 0, $from, $port_from);
            
            if ($bytes !== false && $bytes > 0) {
                $received++;
                $total_bytes_received += $bytes;
                
                $latency = (microtime(true) - $start) * 1000;
                $latencies[] = $latency;
            }
            
            usleep(500);
        }
        
        sleep(1);
        while (true) {
            $buffer = '';
            $from = '';
            $port_from = 0;
            $bytes = @socket_recvfrom($socket, $buffer, 65536, 0, $from, $port_from);
            
            if ($bytes === false || $bytes === 0) {
                break;
            }
            
            $received++;
            $total_bytes_received += $bytes;
        }
        
        $duration = microtime(true) - $start_time;
        socket_close($socket);
        
        $packet_loss = $sent > 0 ? (($sent - $received) / $sent) * 100 : 0;
        $throughput = $sent / $duration;
        $bandwidth_sent = $total_bytes_sent / $duration / 1024;
        $bandwidth_recv = $total_bytes_received / $duration / 1024;
        
        if (!empty($latencies)) {
            sort($latencies);
            $avg_latency = array_sum($latencies) / count($latencies);
            $p50_latency = $latencies[intval(count($latencies) * 0.5)];
            $p95_latency = $latencies[intval(count($latencies) * 0.95)];
            $p99_latency = $latencies[intval(count($latencies) * 0.99)];
        } else {
            $avg_latency = $p50_latency = $p95_latency = $p99_latency = 0;
        }
        
        echo "\n=== UDP Server Results ===\n";
        echo "Duration: " . round($duration, 2) . " seconds\n";
        echo "Packets sent: {$sent}\n";
        echo "Packets received: {$received}\n";
        echo "Packet loss: " . round($packet_loss, 2) . "%\n";
        echo "Bytes sent: " . $this->formatBytes($total_bytes_sent) . "\n";
        echo "Bytes received: " . $this->formatBytes($total_bytes_received) . "\n";
        echo "Throughput: " . round($throughput, 2) . " packets/sec\n";
        echo "Bandwidth (sent): " . round($bandwidth_sent, 2) . " KB/s\n";
        echo "Bandwidth (recv): " . round($bandwidth_recv, 2) . " KB/s\n";
        echo "\nLatency (ms):\n";
        echo "  Average: " . round($avg_latency, 2) . "\n";
        echo "  P50: " . round($p50_latency, 2) . "\n";
        echo "  P95: " . round($p95_latency, 2) . "\n";
        echo "  P99: " . round($p99_latency, 2) . "\n";
        
        $this->results['udp'] = [
            'duration' => $duration,
            'packets' => $sent,
            'packet_loss' => $packet_loss,
            'throughput' => $throughput,
            'avg_latency' => $avg_latency,
        ];
    }
    
    /**
     * Format bytes to human readable
     */
    private function formatBytes($bytes) {
        if ($bytes < 1024) {
            return $bytes . ' B';
        } elseif ($bytes < 1048576) {
            return round($bytes / 1024, 2) . ' KB';
        } else {
            return round($bytes / 1048576, 2) . ' MB';
        }
    }
}

// Main execution
if ($argc < 2) {
    echo "Usage: php stress_test.php [tcp|udp|all]\n";
    exit(1);
}

$test_type = strtolower($argv[1]);

$tester = new StressTest();

switch ($test_type) {
    case 'tcp':
        $tester->testTCPServer();
        break;
    
    case 'udp':
        $tester->testUDPServer();
        break;
    
    case 'all':
        echo "Running all tests...\n\n";
        $tester->testTCPServer();
        $tester->testUDPServer();
        break;
    
    default:
        echo "Unknown test type: {$test_type}\n";
        exit(1);
}

echo "\n=== Benchmark Complete ===\n";