<?php
/**
 * TCP Echo Server sử dụng stream_select()
 * 
 * Đây là ví dụ cơ bản nhất về I/O Multiplexing trong PHP.
 * Server này xử lý nhiều clients trên một process đơn.
 * 
 * Cách hoạt động:
 * 1. Tạo listening socket (non-blocking)
 * 2. Loop vô hạn:
 *    - Accept kết nối mới (non-blocking)
 *    - Dùng stream_select() để chờ data từ clients
 *    - Echo lại data nhận được
 *    - Xóa connection khi client disconnect
 * 
 * Test: telnet localhost 8000
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/ServerLogger.php';

class TCPEchoServer {
    private $server_socket;
    private $connections = [];
    private $logger;
    private $config;
    private $stats = [
        'total_connections' => 0,
        'active_connections' => 0,
        'bytes_received' => 0,
        'bytes_sent' => 0,
        'messages_processed' => 0,
    ];
    
    public function __construct() {
        $this->config = get_config('TCP_ECHO');
        $this->logger = new ServerLogger(
            ServerLogger::INFO,
            get_config('LOG.file'),
            get_config('LOG.console')
        );
    }
    
    /**
     * Khởi tạo và chạy server
     */
    public function start() {
        $this->logger->info("=== TCP Echo Server với stream_select() ===");
        $this->logger->info("Đang khởi động...");
        
        // Tạo listening socket
        $address = "tcp://{$this->config['host']}:{$this->config['port']}";
        $this->server_socket = stream_socket_server(
            $address,
            $errno,
            $errstr,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN
        );
        
        if (!$this->server_socket) {
            $this->logger->error("Không thể tạo server", [
                'error' => $errstr,
                'errno' => $errno
            ]);
            exit(1);
        }
        
        // BẮT BUỘC: Set non-blocking mode
        stream_set_blocking($this->server_socket, false);
        
        // Disable buffering để tránh bug với stream_select
        stream_set_read_buffer($this->server_socket, 0);
        stream_set_write_buffer($this->server_socket, 0);
        
        $this->logger->info("Server đang lắng nghe", [
            'address' => $this->config['host'],
            'port' => $this->config['port']
        ]);
        $this->logger->info("Nhấn Ctrl+C để dừng server\n");
        
        // Đăng ký signal handler để dọn dẹp khi tắt
        if (function_exists('pcntl_signal')) {
            pcntl_signal(SIGINT, [$this, 'shutdown']);
            pcntl_signal(SIGTERM, [$this, 'shutdown']);
        }
        
        // Chạy event loop
        $this->eventLoop();
    }
    
    /**
     * Event loop chính - trái tim của server
     */
    private function eventLoop() {
        $last_stats_time = time();
        
        while (true) {
            // Xử lý signals (nếu có pcntl)
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }
            
            // Bước 1: Accept kết nối mới (non-blocking)
            $this->acceptNewConnections();
            
            // Bước 2: Nếu không có connections, chờ một chút
            if (empty($this->connections)) {
                usleep(100000); // 100ms
                continue;
            }
            
            // Bước 3: Chuẩn bị mảng cho stream_select()
            // LƯU Ý: stream_select() sẽ MODIFY mảng $read!
            // Vì vậy phải tạo copy mỗi lần
            $read = $this->connections;
            $write = null;
            $except = null;
            
            // Bước 4: Chờ activity từ clients
            // Timeout = 0.2 giây (200,000 microseconds)
            $num_changed = @stream_select(
                $read,
                $write,
                $except,
                0,
                200000
            );
            
            if ($num_changed === false) {
                $this->logger->error("stream_select() thất bại");
                break;
            }
            
            if ($num_changed === 0) {
                // Timeout, không có activity
                continue;
            }
            
            // Bước 5: Xử lý các connections có data
            // $read bây giờ chỉ chứa những connections sẵn sàng
            foreach ($read as $client) {
                $this->handleClientData($client);
            }
            
            // Hiển thị stats mỗi 10 giây
            if (time() - $last_stats_time >= 10) {
                $this->printStats();
                $last_stats_time = time();
            }
        }
    }
    
    /**
     * Accept kết nối mới (non-blocking)
     */
    private function acceptNewConnections() {
        // @ để suppress warning khi không có connection
        while ($client = @stream_socket_accept($this->server_socket, 0, $peer)) {
            // Set non-blocking cho client
            stream_set_blocking($client, false);
            stream_set_read_buffer($client, 0);
            stream_set_write_buffer($client, 0);
            
            // Lưu connection
            $this->connections[$peer] = $client;
            $this->stats['total_connections']++;
            $this->stats['active_connections']++;
            
            $this->logger->info("Kết nối mới", ['peer' => $peer]);
            
            // Gửi welcome message
            $welcome = "=== TCP Echo Server ===\n";
            $welcome .= "Bạn đã kết nối từ: {$peer}\n";
            $welcome .= "Gõ gì đó để test echo...\n\n";
            fwrite($client, $welcome);
        }
    }
    
    /**
     * Xử lý data từ client
     */
    private function handleClientData($client) {
        $peer = array_search($client, $this->connections, true);
        
        // Kiểm tra connection đã đóng chưa
        if (feof($client)) {
            $this->closeConnection($peer);
            return;
        }
        
        // Đọc data (non-blocking)
        $data = @fread($client, $this->config['buffer_size']);
        
        if ($data === false || $data === '') {
            // Không có data hoặc error
            return;
        }
        
        $bytes_received = strlen($data);
        $this->stats['bytes_received'] += $bytes_received;
        $this->stats['messages_processed']++;
        
        $this->logger->debug("Nhận data", [
            'peer' => $peer,
            'bytes' => $bytes_received,
            'preview' => substr(trim($data), 0, 50)
        ]);
        
        // Echo lại với prefix
        $response = "[ECHO] " . $data;
        $bytes_sent = fwrite($client, $response);
        
        if ($bytes_sent === false) {
            $this->logger->warning("Không thể gửi data", ['peer' => $peer]);
            $this->closeConnection($peer);
            return;
        }
        
        $this->stats['bytes_sent'] += $bytes_sent;
    }
    
    /**
     * Đóng connection với client
     */
    private function closeConnection($peer) {
        if (!isset($this->connections[$peer])) {
            return;
        }
        
        $this->logger->info("Đóng kết nối", ['peer' => $peer]);
        
        fclose($this->connections[$peer]);
        unset($this->connections[$peer]);
        $this->stats['active_connections']--;
    }
    
    /**
     * Hiển thị thống kê
     */
    private function printStats() {
        $this->logger->info("=== Thống kê Server ===", $this->stats);
    }
    
    /**
     * Shutdown gracefully
     */
    public function shutdown() {
        $this->logger->info("\n=== Đang tắt server ===");
        
        // Đóng tất cả connections
        foreach ($this->connections as $peer => $conn) {
            fwrite($conn, "\nServer đang tắt. Goodbye!\n");
            fclose($conn);
        }
        
        // Đóng listening socket
        if (is_resource($this->server_socket)) {
            fclose($this->server_socket);
        }
        
        $this->printStats();
        $this->logger->info("Server đã tắt");
        exit(0);
    }
}

// Chạy server
$server = new TCPEchoServer();
$server->start();
