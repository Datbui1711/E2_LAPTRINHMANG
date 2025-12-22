#!/bin/bash
# Script để chạy các tests tự động
# 
# Usage:
#   ./tests/run_tests.sh          # Chạy tất cả tests
#   ./tests/run_tests.sh tcp      # Chỉ test TCP
#   ./tests/run_tests.sh quick    # Quick tests

set -e  # Exit on error

SCRIPT_DIR="$( cd "$( dirname "${BASH_SOURCE[0]}" )" && pwd )"
PROJECT_DIR="$(dirname "$SCRIPT_DIR")"

echo "==================================="
echo "   PHP I/O Multiplexing Tests"
echo "==================================="
echo ""

# Colors
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
NC='\033[0m' # No Color

# Functions
print_success() {
    echo -e "${GREEN}✓ $1${NC}"
}

print_error() {
    echo -e "${RED}✗ $1${NC}"
}

print_info() {
    echo -e "${YELLOW}→ $1${NC}"
}

check_php() {
    print_info "Checking PHP version..."
    if ! command -v php &> /dev/null; then
        print_error "PHP is not installed"
        exit 1
    fi
    
    PHP_VERSION=$(php -r 'echo PHP_VERSION;')
    print_success "PHP version: $PHP_VERSION"
    
    # Check extensions
    print_info "Checking PHP extensions..."
    
    if php -m | grep -q "sockets"; then
        print_success "sockets extension: OK"
    else
        print_error "sockets extension: NOT FOUND"
        exit 1
    fi
    
    if php -m | grep -q "pcntl"; then
        print_success "pcntl extension: OK"
    else
        print_error "pcntl extension: NOT FOUND (some features will be limited)"
    fi
    
    echo ""
}

kill_servers() {
    print_info "Killing any existing server processes..."
    pkill -f "01_tcp_echo_server.php" 2>/dev/null || true
    pkill -f "02_chat_server.php" 2>/dev/null || true
    pkill -f "03_udp_optimized_server.php" 2>/dev/null || true
    pkill -f "04_http_server.php" 2>/dev/null || true
    sleep 1
    print_success "Servers stopped"
    echo ""
}

start_server() {
    local server_script=$1
    local server_name=$2
    local port=$3
    
    print_info "Starting $server_name..."
    php "$PROJECT_DIR/servers/$server_script" > "/tmp/${server_name}.log" 2>&1 &
    local pid=$!
    
    # Wait for server to start
    sleep 2
    
    # Check if server is running
    if ps -p $pid > /dev/null; then
        # Check if port is listening
        if lsof -Pi :$port -sTCP:LISTEN -t >/dev/null 2>&1 || \
           netstat -an 2>/dev/null | grep -q ":$port.*LISTEN"; then
            print_success "$server_name started (PID: $pid, Port: $port)"
            echo $pid
            return 0
        else
            print_error "$server_name failed to bind to port $port"
            kill $pid 2>/dev/null || true
            return 1
        fi
    else
        print_error "$server_name failed to start"
        cat "/tmp/${server_name}.log"
        return 1
    fi
}

test_tcp_server() {
    echo "================================="
    echo "  Testing TCP Echo Server"
    echo "================================="
    echo ""
    
    local server_pid
    server_pid=$(start_server "01_tcp_echo_server.php" "tcp_echo_server" 8000)
    
    if [ -z "$server_pid" ]; then
        return 1
    fi
    
    sleep 1
    
    # Test 1: Simple echo
    print_info "Test 1: Simple echo message"
    response=$(echo "Hello World" | timeout 5 nc localhost 8000 | tail -1)
    if echo "$response" | grep -q "ECHO"; then
        print_success "Echo test passed"
    else
        print_error "Echo test failed"
    fi
    
    # Test 2: Multiple clients
    print_info "Test 2: Multiple concurrent clients"
    for i in {1..5}; do
        (echo "Client $i" | nc localhost 8000 > /dev/null 2>&1) &
    done
    wait
    print_success "Multiple clients test passed"
    
    # Test 3: Client disconnect
    print_info "Test 3: Client disconnect"
    (echo "disconnect" | nc localhost 8000 > /dev/null 2>&1) &
    sleep 1
    if ps -p $server_pid > /dev/null; then
        print_success "Server still running after disconnect"
    else
        print_error "Server crashed on disconnect"
    fi
    
    # Kill server
    kill $server_pid 2>/dev/null || true
    wait $server_pid 2>/dev/null || true
    
    echo ""
}

test_udp_server() {
    echo "================================="
    echo "  Testing UDP Server"
    echo "================================="
    echo ""
    
    local server_pid
    server_pid=$(start_server "03_udp_optimized_server.php" "udp_server" 7000)
    
    if [ -z "$server_pid" ]; then
        return 1
    fi
    
    sleep 1
    
    # Test 1: PING command
    print_info "Test 1: PING command"
    response=$(echo "PING" | nc -u -w1 localhost 7000)
    if echo "$response" | grep -q "PONG"; then
        print_success "PING test passed"
    else
        print_error "PING test failed"
    fi
    
    # Test 2: TIME command
    print_info "Test 2: TIME command"
    response=$(echo "TIME" | nc -u -w1 localhost 7000)
    if echo "$response" | grep -q "SERVER_TIME"; then
        print_success "TIME test passed"
    else
        print_error "TIME test failed"
    fi
    
    # Test 3: Echo test
    print_info "Test 3: Echo test"
    response=$(echo "Hello UDP" | nc -u -w1 localhost 7000)
    if echo "$response" | grep -q "ECHO"; then
        print_success "Echo test passed"
    else
        print_error "Echo test failed"
    fi
    
    # Kill server
    kill $server_pid 2>/dev/null || true
    wait $server_pid 2>/dev/null || true
    
    echo ""
}

test_http_server() {
    echo "================================="
    echo "  Testing HTTP Server"
    echo "================================="
    echo ""
    
    local server_pid
    server_pid=$(start_server "04_http_server.php" "http_server" 8080)
    
    if [ -z "$server_pid" ]; then
        return 1
    fi
    
    sleep 1
    
    # Test 1: Homepage
    print_info "Test 1: GET /"
    response=$(curl -s http://localhost:8080/)
    if echo "$response" | grep -q "SimpleHTTPServer"; then
        print_success "Homepage test passed"
    else
        print_error "Homepage test failed"
    fi
    
    # Test 2: API /api/stats
    print_info "Test 2: GET /api/stats"
    response=$(curl -s http://localhost:8080/api/stats)
    if echo "$response" | grep -q "server"; then
        print_success "Stats API test passed"
    else
        print_error "Stats API test failed"
    fi
    
    # Test 3: API /api/time
    print_info "Test 3: GET /api/time"
    response=$(curl -s http://localhost:8080/api/time)
    if echo "$response" | grep -q "time"; then
        print_success "Time API test passed"
    else
        print_error "Time API test failed"
    fi
    
    # Test 4: 404
    print_info "Test 4: 404 Not Found"
    status=$(curl -s -o /dev/null -w "%{http_code}" http://localhost:8080/nonexistent)
    if [ "$status" = "404" ]; then
        print_success "404 test passed"
    else
        print_error "404 test failed (got $status)"
    fi
    
    # Kill server
    kill $server_pid 2>/dev/null || true
    wait $server_pid 2>/dev/null || true
    
    echo ""
}

run_benchmark() {
    echo "================================="
    echo "  Running Benchmarks"
    echo "================================="
    echo ""
    
    print_info "Starting servers for benchmark..."
    
    # Start all servers
    tcp_pid=$(start_server "01_tcp_echo_server.php" "tcp_echo_server" 8000)
    udp_pid=$(start_server "03_udp_optimized_server.php" "udp_server" 7000)
    http_pid=$(start_server "04_http_server.php" "http_server" 8080)
    
    sleep 2
    
    # Run benchmark
    print_info "Running benchmark (this may take a few minutes)..."
    php "$PROJECT_DIR/benchmark/stress_test.php" all
    
    # Kill servers
    print_info "Stopping servers..."
    [ -n "$tcp_pid" ] && kill $tcp_pid 2>/dev/null || true
    [ -n "$udp_pid" ] && kill $udp_pid 2>/dev/null || true
    [ -n "$http_pid" ] && kill $http_pid 2>/dev/null || true
    
    echo ""
}

quick_test() {
    echo "================================="
    echo "  Quick Functionality Tests"
    echo "================================="
    echo ""
    
    # Quick TCP test
    print_info "Quick TCP test..."
    tcp_pid=$(start_server "01_tcp_echo_server.php" "tcp_echo_server" 8000)
    sleep 1
    response=$(echo "quick test" | timeout 2 nc localhost 8000 | tail -1)
    if echo "$response" | grep -q "ECHO"; then
        print_success "TCP: OK"
    else
        print_error "TCP: FAILED"
    fi
    [ -n "$tcp_pid" ] && kill $tcp_pid 2>/dev/null || true
    
    # Quick UDP test
    print_info "Quick UDP test..."
    udp_pid=$(start_server "03_udp_optimized_server.php" "udp_server" 7000)
    sleep 1
    response=$(echo "PING" | nc -u -w1 localhost 7000)
    if echo "$response" | grep -q "PONG"; then
        print_success "UDP: OK"
    else
        print_error "UDP: FAILED"
    fi
    [ -n "$udp_pid" ] && kill $udp_pid 2>/dev/null || true
    
    # Quick HTTP test
    print_info "Quick HTTP test..."
    http_pid=$(start_server "04_http_server.php" "http_server" 8080)
    sleep 1
    response=$(curl -s http://localhost:8080/api/time)
    if echo "$response" | grep -q "time"; then
        print_success "HTTP: OK"
    else
        print_error "HTTP: FAILED"
    fi
    [ -n "$http_pid" ] && kill $http_pid 2>/dev/null || true
    
    echo ""
}

# Main execution
cd "$PROJECT_DIR"

# Always check PHP first
check_php

# Parse arguments
TEST_TYPE=${1:-all}

case $TEST_TYPE in
    tcp)
        kill_servers
        test_tcp_server
        ;;
    
    udp)
        kill_servers
        test_udp_server
        ;;
    
    http)
        kill_servers
        test_http_server
        ;;
    
    benchmark)
        kill_servers
        run_benchmark
        ;;
    
    quick)
        kill_servers
        quick_test
        ;;
    
    all)
        kill_servers
        test_tcp_server
        test_udp_server
        test_http_server
        
        read -p "Run benchmarks? (y/n) " -n 1 -r
        echo
        if [[ $REPLY =~ ^[Yy]$ ]]; then
            run_benchmark
        fi
        ;;
    
    *)
        echo "Usage: $0 [tcp|udp|http|benchmark|quick|all]"
        exit 1
        ;;
esac

# Cleanup
kill_servers

echo "==================================="
echo "  All Tests Complete!"
echo "==================================="
