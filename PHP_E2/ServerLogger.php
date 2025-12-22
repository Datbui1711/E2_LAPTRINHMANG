<?php
/**
 * Class để logging với format đẹp và màu sắc
 */

class ServerLogger {
    const DEBUG = 0;
    const INFO = 1;
    const WARNING = 2;
    const ERROR = 3;
    
    private $level_map = [
        0 => 'DEBUG',
        1 => 'INFO',
        2 => 'WARNING',
        3 => 'ERROR',
    ];
    
    private $color_map = [
        0 => "\033[0;36m",  // Cyan
        1 => "\033[0;32m",  // Green
        2 => "\033[0;33m",  // Yellow
        3 => "\033[0;31m",  // Red
    ];
    
    private $min_level;
    private $log_file;
    private $console_enabled;
    
    public function __construct($min_level = self::INFO, $log_file = null, $console = true) {
        $this->min_level = $min_level;
        $this->log_file = $log_file;
        $this->console_enabled = $console;
    }
    
    public function log($level, $message, $context = []) {
        if ($level < $this->min_level) {
            return;
        }
        
        $timestamp = date('Y-m-d H:i:s');
        $level_name = $this->level_map[$level];
        
        // Format message với context
        if (!empty($context)) {
            $context_str = json_encode($context, JSON_UNESCAPED_UNICODE);
            $full_message = sprintf(
                "[%s] [%s] %s | Context: %s",
                $timestamp,
                $level_name,
                $message,
                $context_str
            );
        } else {
            $full_message = sprintf(
                "[%s] [%s] %s",
                $timestamp,
                $level_name,
                $message
            );
        }
        
        // Console output với màu
        if ($this->console_enabled) {
            $color = $this->color_map[$level];
            $reset = "\033[0m";
            echo $color . $full_message . $reset . "\n";
        }
        
        // File output (không có màu)
        if ($this->log_file) {
            file_put_contents(
                $this->log_file,
                $full_message . "\n",
                FILE_APPEND | LOCK_EX
            );
        }
    }
    
    public function debug($message, $context = []) {
        $this->log(self::DEBUG, $message, $context);
    }
    
    public function info($message, $context = []) {
        $this->log(self::INFO, $message, $context);
    }
    
    public function warning($message, $context = []) {
        $this->log(self::WARNING, $message, $context);
    }
    
    public function error($message, $context = []) {
        $this->log(self::ERROR, $message, $context);
    }
}
