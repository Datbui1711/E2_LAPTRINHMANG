# Hướng Dẫn Chi Tiết: I/O Multiplexing với PHP

## 📚 Mục Lục
1. [Giới thiệu](#giới-thiệu)
2. [Cài đặt](#cài-đặt)
3. [Chạy từng Server](#chạy-từng-server)
4. [Kiến thức Cần biết](#kiến-thức-cần-biết)
5. [Troubleshooting](#troubleshooting)

---

## Giới thiệu

Project này demo các kỹ thuật I/O Multiplexing trong PHP:
- **stream_select()**: High-level API cho select()
- **socket_select()**: Low-level BSD socket API
- **Non-blocking I/O**: Không chờ đợi, xử lý ngay
- **Event-driven architecture**: Phản ứng với events

### Tại sao cần I/O Multiplexing?

**Vấn đề:**
