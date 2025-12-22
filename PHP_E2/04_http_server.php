<?php
/**
 * Simple HTTP Server sử dụng stream_select()
 *
 * Server này xử lý HTTP requests đơn giản.
 * Hỗ trợ:
 * - Serve static files (HTML, CSS, JS, images)
 * - JSON API endpoints
 * - Directory listing
 *
 * Đây là demo về cách parse HTTP protocol và build response.
 * Trong production nên dùng Nginx hoặc Apache.
 *
 * Test: http://localhost:8080
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/ServerLogger.php';

class SimpleHTTPServer {
    private $server_socket;
    private $connections = [];
    private $logger;
    private $config;
    private $document_root;
    private $running = false;

    // MIME types
    private $mime_types = [
        'html' => 'text/html',
        'htm'  => 'text/html',
        'css'  => 'text/css',
        'js'   => 'application/javascript',
        'json' => 'application/json',
        'txt'  => 'text/plain',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'gif'  => 'image/gif',
        'svg'  => 'image/svg+xml',
        'ico'  => 'image/x-icon',
    ];

    public function __construct() {
        $this->config = get_config('HTTP');
        $this->logger = new ServerLogger(
            ServerLogger::INFO,
            get_config('LOG.file'),
            get_config('LOG.console')
        );

        // Tạo document root nếu chưa có
        $this->document_root = $this->config['document_root'];
        if (!is_dir($this->document_root)) {
            mkdir($this->document_root, 0755, true);
            $this->createDefaultIndex();
        }
    }

    public function start() {
        $this->logger->info("=== Simple HTTP Server ===");

        $address = "tcp://{$this->config['host']}:{$this->config['port']}";
        $this->server_socket = stream_socket_server(
            $address,
            $errno,
            $errstr,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN
        );

        if (!$this->server_socket) {
            $this->logger->error("Không thể tạo server", [
                'error' => $errstr
            ]);
            exit(1);
        }

        stream_set_blocking($this->server_socket, false);

        $this->logger->info("HTTP Server đang chạy", [
            'url' => "http://{$this->config['host']}:{$this->config['port']}",
            'document_root' => $this->document_root
        ]);

        if (function_exists('pcntl_signal')) {
            pcntl_signal(SIGINT, [$this, 'shutdown']);
            pcntl_signal(SIGTERM, [$this, 'shutdown']);
        }

        $this->running = true;
        $this->eventLoop();
    }

    private function eventLoop() {
        while ($this->running) {
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }

            // Accept connections (non-blocking)
            while ($client = @stream_socket_accept($this->server_socket, 0, $peer)) {
                stream_set_blocking($client, false);
                $this->connections[$peer] = [
                    'socket'       => $client,
                    'buffer'       => '',
                    'connected_at' => time(),
                ];

                $this->logger->debug("New HTTP connection", ['peer' => $peer]);
            }

            if (empty($this->connections)) {
                usleep(100000);
                continue;
            }

            // Prepare for select
            $read   = array_column($this->connections, 'socket');
            $write  = null;
            $except = null;

            $num_changed = @stream_select($read, $write, $except, 0, 200000);

            if ($num_changed < 1) {
                continue;
            }

            // Handle requests
            foreach ($read as $client) {
                $this->handleHTTPRequest($client);
            }
        }
    }

    private function handleHTTPRequest($client) {
        // Tìm peer
        $peer = null;
        foreach ($this->connections as $p => $conn) {
            if ($conn['socket'] === $client) {
                $peer = $p;
                break;
            }
        }

        if (!$peer) return;

        // Check connection closed
        if (feof($client)) {
            $this->closeConnection($peer);
            return;
        }

        // Read data
        $data = fread($client, 8192);

        if ($data === false || $data === '') {
            return;
        }

        // Append to buffer
        $this->connections[$peer]['buffer'] .= $data;

        // Check if complete request (ends with \r\n\r\n)
        if (strpos($this->connections[$peer]['buffer'], "\r\n\r\n") === false) {
            return; // Chưa đủ data
        }

        // Parse and respond
        $request = $this->connections[$peer]['buffer'];
        $this->processHTTPRequest($client, $peer, $request);

        // Close connection (HTTP/1.0 style)
        $this->closeConnection($peer);
    }

    private function processHTTPRequest($client, $peer, $request) {
        // Parse request line
        $lines = explode("\r\n", $request);
        $request_line = $lines[0];

        $this->logger->info("HTTP Request", [
            'peer'    => $peer,
            'request' => $request_line
        ]);

        // Parse: GET /path HTTP/1.1
        if (!preg_match('/^(\w+)\s+(\S+)\s+HTTP\/[\d.]+$/', $request_line, $matches)) {
            $this->sendResponse($client, 400, 'Bad Request');
            return;
        }

        $method = $matches[1];
        $uri    = $matches[2];

        // Route request
        if ($method === 'GET') {
            $this->handleGET($client, $uri);
        } elseif ($method === 'POST') {
            $this->handlePOST($client, $uri, $request);
        } else {
            $this->sendResponse($client, 405, 'Method Not Allowed');
        }
    }

    private function handleGET($client, $uri) {
        // API endpoints
        if ($uri === '/api/stats') {
            $this->sendJSON($client, [
                'server'             => 'SimpleHTTPServer',
                'version'            => '1.0',
                'active_connections' => count($this->connections),
                'uptime'             => time() - ($_SERVER['REQUEST_TIME'] ?? time()),
            ]);
            return;
        }

        if ($uri === '/api/time') {
            $this->sendJSON($client, [
                'time'      => date('Y-m-d H:i:s'),
                'timestamp' => time(),
            ]);
            return;
        }

        // Serve static file
        $this->serveStaticFile($client, $uri);
    }

    private function handlePOST($client, $uri, $request) {
        // Parse body
        $parts = explode("\r\n\r\n", $request, 2);
        $body  = $parts[1] ?? '';

        if ($uri === '/api/echo') {
            $this->sendJSON($client, [
                'received' => $body,
                'length'   => strlen($body),
            ]);
            return;
        }

        $this->sendResponse($client, 404, 'Not Found');
    }

    private function serveStaticFile($client, $uri) {
        // Security: prevent directory traversal
        $uri = parse_url($uri, PHP_URL_PATH);
        $uri = str_replace('..', '', $uri);

        // Default to index.html
        if ($uri === '/') {
            $uri = '/index.html';
        }

        $file_path = $this->document_root . $uri;

        if (!file_exists($file_path)) {
            $this->sendResponse(
                $client,
                404,
                'Not Found',
                'text/html',
                '<h1>404 Not Found</h1><p>File not found: ' . htmlspecialchars($uri) . '</p>'
            );
            return;
        }

        if (is_dir($file_path)) {
            $this->sendDirectoryListing($client, $uri, $file_path);
            return;
        }

        // Get MIME type
        $ext  = pathinfo($file_path, PATHINFO_EXTENSION);
        $mime = $this->mime_types[$ext] ?? 'application/octet-stream';

        // Read and send file
        $content = file_get_contents($file_path);
        $this->sendResponse($client, 200, 'OK', $mime, $content);
    }

    private function sendDirectoryListing($client, $uri, $path) {
        $files = scandir($path);

        $html  = '<html><head><title>Directory Listing</title></head><body>';
        $html .= '<h1>Directory: ' . htmlspecialchars($uri) . '</h1><ul>';

        foreach ($files as $file) {
            if ($file === '.') continue;

            $link  = rtrim($uri, '/') . '/' . $file;
            $html .= '<li><a href="' . htmlspecialchars($link) . '">'
                  .  htmlspecialchars($file) . '</a></li>';
        }

        $html .= '</ul></body></html>';

        $this->sendResponse($client, 200, 'OK', 'text/html', $html);
    }

    private function sendJSON($client, $data) {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        $this->sendResponse($client, 200, 'OK', 'application/json', $json);
    }

    private function sendResponse($client, $code, $status, $content_type = 'text/html', $body = null) {
        if ($body === null) {
            $body = "<h1>{$code} {$status}</h1>";
        }

        $response  = "HTTP/1.1 {$code} {$status}\r\n";
        $response .= "Server: SimpleHTTPServer/1.0\r\n";
        $response .= "Content-Type: {$content_type}; charset=UTF-8\r\n";
        $response .= "Content-Length: " . strlen($body) . "\r\n";
        $response .= "Connection: close\r\n";
        $response .= "\r\n";
        $response .= $body;

        fwrite($client, $response);
    }

    private function closeConnection($peer) {
        if (isset($this->connections[$peer])) {
            fclose($this->connections[$peer]['socket']);
            unset($this->connections[$peer]);
        }
    }

    private function createDefaultIndex() {
        $html = <<<HTML
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>SimpleHTTPServer</title>
    <style>
        body { font-family: Arial, sans-serif; max-width: 800px; margin: 50px auto; padding: 20px; }
        h1 { color: #333; }
        .endpoint { background: #f4f4f4; padding: 10px; margin: 10px 0; border-radius: 5px; }
        code { background: #e0e0e0; padding: 2px 5px; border-radius: 3px; }
    </style>
</head>
<body>
    <h1>SimpleHTTPServer</h1>
    <p>Server đang chạy thành công!</p>

    <h2>API Endpoints:</h2>
    <div class="endpoint">
        <strong>GET /api/stats</strong><br>
        Lấy thống kê server
    </div>
    <div class="endpoint">
        <strong>GET /api/time</strong><br>
        Lấy thời gian server
    </div>
    <div class="endpoint">
        <strong>POST /api/echo</strong><br>
        Echo lại data được gửi lên
    </div>

    <h2>Test API:</h2>
    <button onclick="testAPI('/api/stats')">Test /api/stats</button>
    <button onclick="testAPI('/api/time')">Test /api/time</button>

    <pre id="result"></pre>

    <script>
        function testAPI(endpoint) {
            fetch(endpoint)
                .then(r => r.json())
                .then(data => {
                    document.getElementById('result').textContent =
                        JSON.stringify(data, null, 2);
                })
                .catch(e => {
                    document.getElementById('result').textContent = 'Error: ' + e;
                });
        }
    </script>
</body>
</html>
HTML;

        file_put_contents($this->document_root . '/index.html', $html);
    }

    public function shutdown() {
        $this->logger->info("\n=== Tắt HTTP Server ===");

        foreach ($this->connections as $conn) {
            fclose($conn['socket']);
        }

        if (is_resource($this->server_socket)) {
            fclose($this->server_socket);
        }

        $this->running = false;
        $this->logger->info("Server đã tắt");
        exit(0);
    }
}

$server = new SimpleHTTPServer();
$server->start();
