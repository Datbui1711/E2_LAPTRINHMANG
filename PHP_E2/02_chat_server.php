<?php
/**
 * Multi-client Chat Server sử dụng socket_select()
 * Version: Stable with Enhanced Error Handling (Windows friendly)
 */

// Define constants cho Windows
if (!defined('SIGINT')) {
    define('SIGINT', 2);
    define('SIGTERM', 15);
}

// EAGAIN/EWOULDBLOCK cho Windows nếu chưa có
if (!defined('SOCKET_EAGAIN')) {
    define('SOCKET_EAGAIN', 11);
}
if (!defined('SOCKET_EWOULDBLOCK')) {
    define('SOCKET_EWOULDBLOCK', 11);
}

// Define MSG_DONTWAIT nếu chưa có
if (!defined('MSG_DONTWAIT')) {
    define('MSG_DONTWAIT', 0x40);
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/ServerLogger.php';

class ChatServer {
    /** @var resource|Socket|false */
    private $server;

    /** @var array<resource|Socket> */
    private $clients = [];

    /** @var array */
    private $client_info = [];

    /** @var ServerLogger */
    private $logger;

    /** @var array */
    private $config;

    public function __construct() {
        $this->config = get_config('CHAT');
        $this->logger = new ServerLogger(
            ServerLogger::INFO,
            get_config('LOG.file'),
            get_config('LOG.console')
        );
    }

    public function start() {
        $this->logger->info("=== Chat Server với socket_select() ===");

        // Tạo TCP socket
        $this->server = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        if ($this->server === false) {
            $this->logger->error("socket_create() thất bại", [
                'error' => socket_strerror(socket_last_error())
            ]);
            exit(1);
        }

        // Cho phép reuse address
        socket_set_option($this->server, SOL_SOCKET, SO_REUSEADDR, 1);

        // Bind và listen
        if (!socket_bind($this->server, $this->config['host'], $this->config['port'])) {
            $error = socket_strerror(socket_last_error($this->server));
            $this->logger->error("Không thể bind", ['error' => $error]);
            exit(1);
        }

        socket_listen($this->server, $this->config['max_connections']);

        // Set non-blocking
        socket_set_nonblock($this->server);

        $this->logger->info("Server đang chạy", [
            'host' => $this->config['host'],
            'port' => $this->config['port']
        ]);
        $this->logger->info("Chờ clients kết nối...\n");

        // clients array luôn có listening socket ở đầu
        $this->clients[] = $this->server;

        // Signal handler
        if (function_exists('pcntl_signal')) {
            pcntl_signal(SIGINT, [$this, 'shutdown']);
        }

        $this->eventLoop();
    }

    private function eventLoop() {
        while (true) {
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }

            $read   = $this->clients;
            $write  = null;
            $except = null;

            // Wait for activity
            $num_changed = @socket_select($read, $write, $except, 1);

            if ($num_changed === false) {
                $this->logger->error("socket_select() thất bại");
                break;
            }

            if ($num_changed < 1) {
                continue;
            }

            // Kết nối mới
            if (in_array($this->server, $read, true)) {
                $this->acceptNewClient();
                $key = array_search($this->server, $read, true);
                unset($read[$key]);
            }

            // Data từ các client
            foreach ($read as $client) {
                $this->handleClientData($client);
            }
        }
    }

    private function acceptNewClient() {
        $new_client = @socket_accept($this->server);
        if ($new_client === false) {
            return;
        }

        socket_set_option($new_client, SOL_SOCKET, SO_KEEPALIVE, 1);
        socket_set_nonblock($new_client);

        $ip = '';
        $port = 0;
        socket_getpeername($new_client, $ip, $port);
        $peer = "{$ip}:{$port}";

        $this->clients[] = $new_client;
        $client_id = spl_object_id($new_client);

        $this->client_info[$client_id] = [
            'peer'      => $peer,
            'ip'        => $ip,
            'port'      => $port,
            'username'  => null,
            'joined_at' => time(),
            'buffer'    => '',   // buffer đọc theo dòng
        ];

        $this->logger->info("Client mới kết nối", ['peer' => $peer]);

        $welcome  = "=== Welcome to Chat Server ===\n";
        $welcome .= "Có " . (count($this->clients) - 1) . " người đang online\n";
        $welcome .= "Gõ username của bạn để bắt đầu:\n";

        @socket_write($new_client, $welcome, strlen($welcome));
    }

    /**
     * @param resource|Socket $client
     */
    private function handleClientData($client) {
        $client_id = spl_object_id($client);
        $info = $this->client_info[$client_id] ?? null;

        if (!$info) {
            $this->logger->warning("Client không có info, removing", ['id' => $client_id]);
            $this->removeClient($client);
            return;
        }

        // Đọc binary, không dựa vào PHP_NORMAL_READ
        $chunk = @socket_read($client, $this->config['buffer_size'], PHP_BINARY_READ);

        if ($chunk === false) {
            $error = socket_last_error($client);

            if ($error === SOCKET_EAGAIN || $error === SOCKET_EWOULDBLOCK || $error === 0) {
                socket_clear_error($client);
                return;    // không có dữ liệu mới
            }

            $this->logger->info("Client read error", [
                'peer' => $info['peer'],
                'username' => $info['username'],
                'error' => socket_strerror($error)
            ]);

            socket_clear_error($client);
            $this->removeClient($client);
            return;
        }

        // 0 bytes => peer đóng
        if ($chunk === '' || strlen($chunk) === 0) {
            $this->logger->info("Client closed connection", [
                'peer' => $info['peer'],
                'username' => $info['username']
            ]);
            $this->removeClient($client);
            return;
        }

        // Ghép vào buffer và xử lý theo từng dòng (\n)
        $this->client_info[$client_id]['buffer'] .= $chunk;
        $buffer = &$this->client_info[$client_id]['buffer'];

        while (($pos = strpos($buffer, "\n")) !== false) {
            $line = substr($buffer, 0, $pos);
            $buffer = substr($buffer, $pos + 1);

            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $this->logger->debug("Received from client", [
                'peer' => $info['peer'],
                'username' => $info['username'],
                'data_length' => strlen($line),
                'data_preview' => substr($line, 0, 50)
            ]);

            // Nếu chưa có username
            if ($this->client_info[$client_id]['username'] === null) {
                $this->handleUsername($client, $line);
                continue;
            }

            // Commands
            if ($line[0] === '/') {
                $this->handleCommand($client, $line);
                continue;
            }

            // Broadcast message
            $this->broadcastMessage($client, $line);
        }
    }

    /**
     * @param resource|Socket $client
     */
    private function handleUsername($client, $username) {
        $client_id = spl_object_id($client);

        $this->logger->info("Processing username", [
            'peer' => $this->client_info[$client_id]['peer'],
            'username' => $username
        ]);

        if (strlen($username) < 3 || strlen($username) > 20) {
            $msg  = "Username phải từ 3-20 ký tự!\n";
            $msg .= "Gõ username của bạn để bắt đầu:\n";
            @socket_write($client, $msg, strlen($msg));
            return;
        }

        foreach ($this->client_info as $cid => $info) {
            if ($info['username'] === $username && $cid !== $client_id) {
                $msg  = "Username '{$username}' đã được sử dụng!\n";
                $msg .= "Gõ username khác:\n";
                @socket_write($client, $msg, strlen($msg));
                return;
            }
        }

        $this->client_info[$client_id]['username'] = $username;

        $this->logger->info("Client set username", [
            'peer' => $this->client_info[$client_id]['peer'],
            'username' => $username
        ]);

        $welcome  = "\n✓ Xin chào {$username}!\n";
        $welcome .= "Commands: /list, /quit\n";
        $welcome .= "Bắt đầu chat...\n\n";

        @socket_write($client, $welcome, strlen($welcome));

        $join_msg = "*** {$username} đã tham gia chat! ***\n";
        $this->broadcast($join_msg, $client);
    }

    /**
     * @param resource|Socket $client
     */
    private function handleCommand($client, $command) {
        $client_id = spl_object_id($client);
        $username = $this->client_info[$client_id]['username'];

        $parts = explode(' ', $command);
        $cmd = strtolower($parts[0]);

        $this->logger->debug("Command received", [
            'username' => $username,
            'command' => $cmd
        ]);

        switch ($cmd) {
            case '/list':
                $list = "\n=== Online Users ===\n";
                $count = 0;
                foreach ($this->client_info as $info) {
                    if ($info['username']) {
                        $list .= "- {$info['username']} ({$info['ip']})\n";
                        $count++;
                    }
                }
                $list .= "Total: {$count} user(s)\n\n";
                @socket_write($client, $list, strlen($list));
                break;

            case '/quit':
            case '/q':
                $msg = "Goodbye {$username}!\n";
                @socket_write($client, $msg, strlen($msg));
                $this->logger->info("Client quit", ['username' => $username]);
                $this->removeClient($client);
                break;

            case '/help':
                $help  = "\n=== Commands ===\n";
                $help .= "/list - Xem ai đang online\n";
                $help .= "/quit hoặc /q - Thoát\n";
                $help .= "/help - Hiển thị help\n\n";
                @socket_write($client, $help, strlen($help));
                break;

            default:
                $msg = "Unknown command: {$cmd}\nType /help for commands\n";
                @socket_write($client, $msg, strlen($msg));
        }
    }

    /**
     * @param resource|Socket $sender
     */
    private function broadcastMessage($sender, $message) {
        $client_id = spl_object_id($sender);
        $username = $this->client_info[$client_id]['username'];

        $this->logger->info("Broadcasting message", [
            'from' => $username,
            'message' => substr($message, 0, 50)
        ]);

        $timestamp = date('H:i:s');
        $formatted = "[{$timestamp}] {$username}: {$message}\n";
        $this->broadcast($formatted, $sender);
    }

    /**
     * @param resource|Socket|null $exclude
     */
    private function broadcast($message, $exclude = null) {
        $sent_count = 0;

        foreach ($this->clients as $client) {
            if ($client === $this->server || $client === $exclude) {
                continue;
            }

            $client_id = spl_object_id($client);
            if (isset($this->client_info[$client_id]) &&
                $this->client_info[$client_id]['username'] !== null) {

                $sent = @socket_write($client, $message, strlen($message));
                if ($sent !== false) {
                    $sent_count++;
                }
            }
        }

        $this->logger->debug("Broadcast sent", ['recipients' => $sent_count]);
    }

    /**
     * @param resource|Socket $client
     */
    private function removeClient($client) {
        $client_id = spl_object_id($client);
        $info = $this->client_info[$client_id] ?? null;

        if ($info) {
            $this->logger->info("Removing client", [
                'peer' => $info['peer'],
                'username' => $info['username']
            ]);

            if ($info['username']) {
                $msg = "*** {$info['username']} đã rời khỏi chat ***\n";
                $this->broadcast($msg, $client);
            }

            unset($this->client_info[$client_id]);
        }

        $key = array_search($client, $this->clients, true);
        if ($key !== false) {
            unset($this->clients[$key]);
        }

        @socket_close($client);

        $this->logger->debug("Client removed, remaining", [
            'count' => count($this->clients) - 1
        ]);
    }

    public function shutdown() {
        $this->logger->info("\n=== Tắt Chat Server ===");

        $msg = "\nServer đang tắt. Goodbye!\n";
        $this->broadcast($msg);

        foreach ($this->clients as $client) {
            if ($client !== $this->server) {
                @socket_close($client);
            }
        }

        if ($this->server !== false && $this->server !== null) {
            socket_close($this->server);
        }

        $this->logger->info("Server đã tắt");
        exit(0);
    }
}

$server = new ChatServer();
$server->start();
