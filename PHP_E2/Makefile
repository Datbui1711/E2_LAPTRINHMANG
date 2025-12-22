# Makefile để dễ dàng chạy các lệnh thường dùng

.PHONY: help tcp udp http chat test benchmark clean

help:
	@echo "PHP I/O Multiplexing Project"
	@echo ""
	@echo "Commands:"
	@echo "  make tcp          - Start TCP Echo Server"
	@echo "  make udp          - Start UDP Server"
	@echo "  make http         - Start HTTP Server"
	@echo "  make chat         - Start Chat Server"
	@echo "  make test         - Run all tests"
	@echo "  make benchmark    - Run benchmarks"
	@echo "  make clean        - Clean logs and temp files"
	@echo "  make kill         - Kill all running servers"

tcp:
	@echo "Starting TCP Echo Server..."
	php servers/01_tcp_echo_server.php

udp:
	@echo "Starting UDP Server..."
	php servers/03_udp_optimized_server.php

http:
	@echo "Starting HTTP Server..."
	php servers/04_http_server.php

chat:
	@echo "Starting Chat Server..."
	php servers/02_chat_server.php

test:
	@echo "Running tests..."
	@chmod +x tests/run_tests.sh
	./tests/run_tests.sh quick

test-all:
	@echo "Running all tests..."
	@chmod +x tests/run_tests.sh
	./tests/run_tests.sh all

benchmark:
	@echo "Running benchmarks..."
	php benchmark/stress_test.php all

clean:
	@echo "Cleaning up..."
	rm -rf logs/*.log
	rm -rf tmp/*
	rm -rf /tmp/*_server.log
	@echo "Done!"

kill:
	@echo "Killing servers..."
	@pkill -f "01_tcp_echo_server.php" || true
	@pkill -f "02_chat_server.php" || true
	@pkill -f "03_udp_optimized_server.php" || true
	@pkill -f "04_http_server.php" || true
	@echo "All servers stopped"

# Client shortcuts
client-tcp:
	php clients/tcp_client.php --interactive

client-chat:
	@read -p "Enter username: " username; \
	php clients/chat_client.php "$$username"

client-udp:
	php clients/udp_client.php

# Development helpers
dev-tcp:
	@make kill
	@make tcp &
	@sleep 2
	@make client-tcp

dev-chat:
	@make kill
	@make chat &
	@sleep 2
	@make client-chat
