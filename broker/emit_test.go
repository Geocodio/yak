package main

import (
	"bytes"
	"context"
	"fmt"
	"io"
	"log/slog"
	"net"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/alicebob/miniredis/v2"
	"github.com/redis/go-redis/v9"
)

// swallowProxy forwards to a target until hang is set; then it reads and drops everything in both directions.
type swallowProxy struct {
	listener net.Listener
	hang     atomic.Bool
	// bytesPerSecond slows the link down while it is above zero.
	bytesPerSecond atomic.Int64
	// appendConnections counts the connections that carried an XADD.
	appendConnections atomic.Int32
}

func newSwallowProxy(t *testing.T, target string) *swallowProxy {
	t.Helper()
	listener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	proxy := &swallowProxy{listener: listener}
	t.Cleanup(func() { _ = listener.Close() })
	go func() {
		for {
			client, err := listener.Accept()
			if err != nil {
				return
			}
			upstream, err := net.Dial("tcp", target)
			if err != nil {
				_ = client.Close()
				continue
			}
			go proxy.copy(upstream, client)
			go proxy.copy(client, upstream)
		}
	}()
	return proxy
}

func (p *swallowProxy) copy(to, from net.Conn) {
	defer to.Close()
	defer from.Close()
	buffer := make([]byte, 4096)
	begun, total, counted := time.Now(), 0, false
	for {
		count, err := from.Read(buffer)
		if !counted && bytes.Contains(bytes.ToLower(buffer[:count]), []byte("xadd")) {
			counted = true
			p.appendConnections.Add(1)
		}
		if count > 0 && !p.hang.Load() {
			if _, writeErr := to.Write(buffer[:count]); writeErr != nil {
				return
			}
			if rate := p.bytesPerSecond.Load(); rate > 0 {
				total += count
				time.Sleep(time.Until(begun.Add(time.Duration(total) * time.Second / time.Duration(rate))))
			}
		}
		if err != nil {
			return
		}
	}
}

type outage struct {
	server  *miniredis.Miniredis
	broker  *Broker
	spawner *fakeSpawner
	state   *channelState
	proxy   *swallowProxy
	logs    *lockedBuffer
	cancel  context.CancelFunc
	done    chan struct{}
}

// outageBroker runs a broker with one started runner. With viaProxy the broker reaches Redis through a swallowProxy.
// noStopWait makes Run wait for every goroutine, so a line that is never given up fails the test.
func noStopWait(b *Broker) { b.stopWait = time.Hour }

func outageBroker(t *testing.T, viaProxy bool, options ...Option) *outage {
	t.Helper()
	server := miniredis.RunT(t)
	o := &outage{server: server, spawner: &fakeSpawner{}, logs: &lockedBuffer{}, done: make(chan struct{})}
	addr := server.Addr()
	if viaProxy {
		o.proxy = newSwallowProxy(t, addr)
		addr = o.proxy.listener.Addr().String()
	}
	client := newRedisClient(addr, "", "")
	t.Cleanup(func() { _ = client.Close() })
	o.broker = New(client, o.spawner, nil, slog.New(slog.NewTextHandler(o.logs, nil)), append([]Option{noStopWait}, options...)...)
	ctx, cancel := context.WithCancel(context.Background())
	o.cancel = cancel
	go func() { _ = o.broker.Run(ctx); close(o.done) }()
	t.Cleanup(func() {
		cancel()
		<-o.done
	})
	waitFor(t, func() bool { return server.Exists("broker:alive") })
	setup := redis.NewClient(&redis.Options{Addr: server.Addr()})
	defer setup.Close()
	setup.SAdd(ctx, "broker:channels", "threads:1")
	setup.XAdd(ctx, &redis.XAddArgs{Stream: "threads:1:in", Values: map[string]any{"command": fmt.Sprintf(serverStartCommand, "c1")}})
	waitFor(t, func() bool { return startedCount(o.spawner) == 1 })
	waitFor(t, func() bool { return server.Exists("threads:1:out") })
	o.broker.mu.Lock()
	o.state = o.broker.channels["threads:1"]
	o.broker.mu.Unlock()
	return o
}

// outEntries reads the out stream straight from miniredis.
func (o *outage) outEntries() []redis.XMessage {
	client := redis.NewClient(&redis.Options{Addr: o.server.Addr()})
	defer client.Close()
	entries, _ := client.XRange(context.Background(), "threads:1:out", "-", "+").Result()
	return entries
}

func (o *outage) waitForRetry(t *testing.T) {
	t.Helper()
	waitFor(t, func() bool { return strings.Contains(strings.Join(o.logs.Lines(), "\n"), "retrying") })
}

func (o *outage) stopWithin(t *testing.T, limit time.Duration) time.Duration {
	t.Helper()
	start := time.Now()
	o.cancel()
	select {
	case <-o.done:
	case <-time.After(limit):
		t.Fatal("Run did not return")
	}
	return time.Since(start)
}

func TestLinesWrittenDuringAnOutageArriveInOrder(t *testing.T) {
	o := outageBroker(t, false)
	o.server.Close()
	go func() {
		for i := 0; i < 50; i++ {
			o.spawner.process(0).Emit(fmt.Sprintf("line-%d", i))
		}
	}()
	// Only the broker's own loop writes this. go-redis repeats a call by itself before that.
	waitFor(t, func() bool {
		return strings.Contains(strings.Join(o.logs.Lines(), "\n"), "append out entry failed, retrying")
	})
	if err := o.server.Restart(); err != nil {
		t.Fatal(err)
	}
	var lines []string
	var sequences []int
	waitFor(t, func() bool {
		lines, sequences = nil, nil
		for _, entry := range o.outEntries() {
			if line, _ := entry.Values["line"].(string); strings.HasPrefix(line, "line-") {
				lines = append(lines, line)
			}
			sequences = append(sequences, toInt(entry.Values["sequence"]))
		}
		return len(lines) == 50
	})
	for i, line := range lines {
		if line != fmt.Sprintf("line-%d", i) {
			t.Fatalf("line %d is %q", i, line)
		}
	}
	for i := 1; i < len(sequences); i++ {
		if sequences[i] != sequences[i-1]+1 {
			t.Fatalf("sequences %v are not consecutive", sequences)
		}
	}
}

func TestKillWorksDuringAnOutage(t *testing.T) {
	o := outageBroker(t, false)
	o.server.Close()
	o.spawner.process(0).Emit("stuck")
	o.waitForRetry(t)
	done := make(chan struct{})
	go func() { o.broker.kill(context.Background(), o.state); close(done) }()
	select {
	case <-done:
	case <-time.After(2 * time.Second):
		t.Fatal("kill waited for Redis")
	}
	if len(o.spawner.killRunnerCalls()) == 0 {
		t.Fatal("runner was not killed")
	}
}

func TestBrokerStopsDuringAnOutage(t *testing.T) {
	o := outageBroker(t, false)
	o.server.Close()
	o.spawner.process(0).Emit("stuck")
	o.waitForRetry(t)
	o.stopWithin(t, 10*time.Second)
}

// A line waiting out a long backoff must wake when the broker stops.
func TestStoppingWakesALineInItsBackoffWait(t *testing.T) {
	longWait := Option(func(b *Broker) { b.firstWait, b.longestWait = time.Hour, time.Hour })
	o := outageBroker(t, false, longWait)
	o.server.Close()
	o.spawner.process(0).Emit("stuck")
	o.waitForRetry(t)
	o.stopWithin(t, 10*time.Second)
}

func TestStoppingWithAHangingRedisEndsAtOnceForWaitingLines(t *testing.T) {
	o := outageBroker(t, true)
	o.proxy.hang.Store(true)
	for i := 0; i < 100; i++ {
		go o.broker.emitLine(o.state, 1, fmt.Sprintf("waiting-%d", i), false)
	}
	time.Sleep(200 * time.Millisecond)
	t.Logf("Run ended %v after the cancel", o.stopWithin(t, 10*time.Second))
}

func TestExitLinesArriveAfterStoppingWithAHealthyRedis(t *testing.T) {
	o := outageBroker(t, false)
	o.stopWithin(t, 10*time.Second)
	waitFor(t, func() bool {
		for _, entry := range o.outEntries() {
			if line, _ := entry.Values["line"].(string); strings.Contains(line, "broker.runner_exited") {
				return true
			}
		}
		return false
	})
}

func TestConcurrentEmittersKeepSequenceOrderInTheStream(t *testing.T) {
	o := outageBroker(t, false)
	var group sync.WaitGroup
	for worker := 0; worker < 8; worker++ {
		group.Add(1)
		go func() {
			defer group.Done()
			for i := 0; i < 100; i++ {
				o.broker.emitBroker(o.state, "broker.test", nil)
				o.broker.emitLine(o.state, 1, "x", false)
			}
		}()
	}
	group.Wait()
	entries := o.outEntries()
	if len(entries) < 1600 {
		t.Fatalf("only %d entries", len(entries))
	}
	for i := 1; i < len(entries); i++ {
		if toInt(entries[i].Values["sequence"]) <= toInt(entries[i-1].Values["sequence"]) {
			t.Fatalf("entry %d has sequence %v after %v", i, entries[i].Values["sequence"], entries[i-1].Values["sequence"])
		}
	}
}

func TestAppendWorksWithoutRun(t *testing.T) {
	server := miniredis.RunT(t)
	client := redis.NewClient(&redis.Options{Addr: server.Addr()})
	defer client.Close()
	broker := New(client, &fakeSpawner{}, nil, slog.New(slog.NewTextHandler(io.Discard, nil)))
	if err := broker.appendUntilTaken(nil, "s", map[string]any{"line": "x"}); err != nil {
		t.Fatal(err)
	}
}

func TestPermanentReplyReturnsAtOnce(t *testing.T) {
	server := miniredis.RunT(t)
	client := redis.NewClient(&redis.Options{Addr: server.Addr()})
	defer client.Close()
	broker := New(client, &fakeSpawner{}, nil, slog.New(slog.NewTextHandler(io.Discard, nil)))
	server.SetError("NOPERM no permissions")
	t.Cleanup(func() { server.SetError("") })
	result := make(chan error, 1)
	go func() { result <- broker.appendUntilTaken(nil, "s", map[string]any{"line": "x"}) }()
	select {
	case err := <-result:
		if err == nil {
			t.Fatal("expected the error")
		}
	case <-time.After(2 * time.Second):
		t.Fatal("append kept retrying a permanent error")
	}
}

func TestPermanentErrorDropsTheLineAndGoesOn(t *testing.T) {
	server := miniredis.RunT(t)
	client := redis.NewClient(&redis.Options{Addr: server.Addr()})
	defer client.Close()
	for message, want := range map[string]bool{
		"NOPERM no permissions": false, "WRONGTYPE wrong kind": false, "OOM out of memory": false, "READONLY replica": false,
		"LOADING loading": true,
	} {
		server.SetError(message)
		if got := isWorthRetrying(client.Ping(context.Background()).Err()); got != want {
			t.Errorf("%s: got %v", message, got)
		}
	}
	server.SetError("")
	if !isWorthRetrying(io.EOF) {
		t.Error("io.EOF is worth retrying")
	}
	dead := redis.NewClient(&redis.Options{Addr: "127.0.0.1:1", MaxRetries: -1})
	defer dead.Close()
	if !isWorthRetrying(dead.Ping(context.Background()).Err()) {
		t.Error("a dial error is worth retrying")
	}
}

func TestTryLimitGrowsWithTheLine(t *testing.T) {
	for size, want := range map[int]time.Duration{1_000: 5 * time.Second, 1_000_000: 15 * time.Second, 8 << 20: 88 * time.Second} {
		if got := tryLimit(strings.Repeat("x", size)); got != want {
			t.Errorf("%d bytes: %v, want %v", size, got, want)
		}
	}
}

func TestALongLineOnASlowLinkArrivesOnceOnOneConnection(t *testing.T) {
	o := outageBroker(t, true)
	app := appClient(t, o.server)
	ctx := context.Background()
	const size = 2_400_000
	countLong := func() (count int) {
		for _, entry := range o.outEntries() {
			if line, _ := entry.Values["line"].(string); len(line) == size {
				count++
			}
		}
		return count
	}
	before := app.XLen(ctx, "threads:1:out").Val()
	o.proxy.bytesPerSecond.Store(400_000)
	o.proxy.appendConnections.Store(0)
	// 2.4 MB at 400 KB per second needs about 6 seconds, longer than the 5 seconds of a normal try.
	o.spawner.process(0).Emit(strings.Repeat("y", size))
	waitFor(t, func() bool { return app.XLen(ctx, "threads:1:out").Val() > before })
	o.proxy.bytesPerSecond.Store(0)
	o.spawner.process(0).Emit("short")
	waitFor(t, func() bool { return app.XLen(ctx, "threads:1:out").Val() == before+2 })
	if count := countLong(); count != 1 || o.proxy.appendConnections.Load() != 1 {
		t.Fatalf("the line arrived %d times over %d connections, logs %v", count, o.proxy.appendConnections.Load(), o.logs.Lines())
	}
}

func TestStoppingDuringALongTryReturnsAfterTheStopWait(t *testing.T) {
	o := outageBroker(t, true, func(b *Broker) { b.stopWait = 500 * time.Millisecond })
	o.proxy.bytesPerSecond.Store(50_000)
	o.spawner.process(0).Emit(strings.Repeat("y", 1_500_000))
	time.Sleep(300 * time.Millisecond)
	if took := o.stopWithin(t, 5*time.Second); took > 3*time.Second {
		t.Fatalf("Run took %v", took)
	}
}

func TestARemovedChannelLeavesNothingWhenRedisIsAwayAtTheRunnersExit(t *testing.T) {
	short := Option(func(b *Broker) { b.forgetWait, b.forgetRetryWait = 300*time.Millisecond, 50*time.Millisecond })
	o := outageBroker(t, false, short)
	o.spawner.killDelay = 500 * time.Millisecond
	app := appClient(t, o.server)
	ctx := context.Background()
	app.SRem(ctx, "broker:channels", "threads:1")
	waitFor(t, func() bool {
		select {
		case <-o.state.forgotten:
			return true
		default:
			return false
		}
	})
	// The kill is still running, so the runner's exit line has not been written yet.
	o.server.Close()
	waitFor(t, func() bool {
		return strings.Contains(strings.Join(o.logs.Lines(), "\n"), "delete channel streams failed")
	})
	if err := o.server.Restart(); err != nil {
		t.Fatal(err)
	}
	waitFor(t, func() bool {
		o.broker.mu.Lock()
		defer o.broker.mu.Unlock()
		return o.broker.channels["threads:1"] == nil
	})
	if app.Exists(ctx, "threads:1:in", "threads:1:out", "threads:1:dead").Val() != 0 || app.HExists(ctx, "broker:containers", "threads:1").Val() {
		t.Fatal("the removed channel left something in Redis")
	}
}
