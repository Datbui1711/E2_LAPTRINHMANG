# PHP I/O Multiplexing với Select/Poll

Project này demo các kỹ thuật I/O Multiplexing trong PHP để xây dựng server hiệu năng cao.

## Mục tiêu Học tập

- Hiểu cách hoạt động của `stream_select()` và `socket_select()`
- Xây dựng server non-blocking xử lý nhiều kết nối đồng thời
- So sánh với mô hình đa luồng và event-driven frameworks
- Tối ưu hóa UDP networking

## Yêu cầu Hệ thống

- PHP 7.4+ (khuyến nghị PHP 8.0+)
- Extension: sockets, pcntl (optional)
- Linux/macOS (Windows có thể chạy nhưng hiệu năng kém)

## Cài đặt

