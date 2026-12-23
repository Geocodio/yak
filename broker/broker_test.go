package main

import (
	"bytes"
	"context"
	"fmt"
	"io"
	"log/slog"
	"net"
	"slices"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/alicebob/miniredis/v2"
	"github.com/redis/go-redis/v9"
)

type harness struct {
	redis   *redis.Client
	spawner *fakeSpawner
	revoker PlaceholderRevoker
	options []Option
	logs    *lockedBuffer
}

func newHarness(t *testing.T, prepare ...func(*harness)) *harness {
	t.Helper()
	server := miniredis.RunT(t)
	h := &harness{
		redis:   redis.NewClient(&redis.Options{Addr: server.Addr()}),
		spawner: &fakeSpawner{},
		logs:    &lockedBuffer{},
	}
	for _, fn := range prepare {
		fn(h)
	}
	ctx, cancel := context.WithCancel(context.Background())
	broker := New(h.redis, h.spawner, h.revoker, slog.New(slog.NewTextHandler(h.logs, nil)), h.options...)
	done := make(chan struct{})
	go func() { _ = broker.Run(ctx); close(done) }()
	t.Cleanup(func() {
		cancel()
		select {
		case <-done:
		case <-time.After(5 * time.Second):
			t.Error("broker did not stop")
		}
		_ = h.redis.Close()
	})
	// Wait for the first refresh so the channel's group exists.
	time.Sleep(50 * time.Millisecond)
	return h
}

// command registers the channel and appends a command to its in stream.
func (h *harness) command(channel string, command string) {
	ctx := context.Background()
	h.redis.SAdd(ctx, "broker:channels", channel)
	h.redis.XAdd(ctx, &redis.XAddArgs{Stream: channel + ":in", Values: map[string]any{"command": command}})
}

// out polls the out stream until the predicate holds and returns the entries.
func (h *harness) out(channel string, done func([]map[string]any) bool) []map[string]any {
	deadline := time.Now().Add(10 * time.Second)
	for {
		raw, _ := h.redis.XRange(context.Background(), channel+":out", "-", "+").Result()
		entries := make([]map[string]any, 0, len(raw))
		for _, entry := range raw {
			entries = append(entries, entry.Values)
		}
		if done(entries) {
			return entries
		}
		if time.Now().After(deadline) {
			panic("timed out waiting for out entries")
		}
		time.Sleep(20 * time.Millisecond)
	}
}

func countLines(entries []map[string]any, needle string) int {
	count := 0
	for _, entry := range entries {
		if line, ok := entry["line"].(string); ok && strings.Contains(line, needle) {
			count++
		}
	}
	return count
}

func atoi(value string) int {
	number, _ := strconv.Atoi(value)
	return number
}

func waitFor(t *testing.T, condition func() bool) {
	t.Helper()
	deadline := time.Now().Add(10 * time.Second)
	for !condition() {
		if time.Now().After(deadline) {
			t.Fatal("timed out")
		}
		time.Sleep(10 * time.Millisecond)
	}
}

func TestBrokerPublishesAHeartbeatWhileRunning(t *testing.T) {
	h := newHarness(t)
	ttl, err := h.redis.TTL(context.Background(), "broker:alive").Result()
	if err != nil || ttl <= 0 {
		t.Fatalf("heartbeat missing or without expiry: ttl=%v err=%v", ttl, err)
	}
}

const startLine = `{"type":"start","model":"m"}`

func TestForgottenChannelStreamsAreDeleted(t *testing.T) {
	h := newHarness(t)
	h.command("oneshot:1", `{"type":"start_runner","container":"c1","uid":1001,"cwd":"/workspace","start":{}}`)
	waitFor(t, func() bool { return h.spawner.startCount() == 1 })
	h.spawner.process(0).Emit(`{"type":"assistant"}`)
	h.out("oneshot:1", func(entries []map[string]any) bool { return countLines(entries, "assistant") == 1 })

	h.redis.SRem(context.Background(), "broker:channels", "oneshot:1")

	waitFor(t, func() bool {
		exists, _ := h.redis.Exists(context.Background(), "oneshot:1:out", "oneshot:1:in").Result()
		return exists == 0
	})
}

func TestReRegisteredChannelSurvivesAnInFlightForget(t *testing.T) {
	h := newHarness(t, func(h *harness) { h.spawner.killDelay = 300 * time.Millisecond })
	ctx := context.Background()
	h.command("oneshot:1", `{"type":"start_runner","container":"c1","uid":1001,"cwd":"/workspace","start":{}}`)
	waitFor(t, func() bool { return h.spawner.startCount() == 1 })

	h.redis.SRem(ctx, "broker:channels", "oneshot:1")
	waitFor(t, func() bool { return h.spawner.killBegunCount() == 1 })
	h.command("oneshot:1", `{"type":"start_runner","container":"c1","uid":1001,"cwd":"/workspace","start":{}}`)

	waitFor(t, func() bool { return h.spawner.startCount() == 2 })
	if exists, _ := h.redis.Exists(ctx, "oneshot:1:out").Result(); exists != 1 {
		t.Fatal("the re-registered channel lost its out stream")
	}
	if h.redis.SIsMember(ctx, "broker:channels", "oneshot:1").Val() == false {
		t.Fatal("channel not registered")
	}
}

func TestOutStreamIsCapped(t *testing.T) {
	h := newHarness(t)
	h.command("threads:1", `{"type":"start_runner","container":"c1","uid":1001,"cwd":"/workspace","start":{}}`)
	waitFor(t, func() bool { return h.spawner.startCount() == 1 })
	h.spawner.process(0).Emit(`{"type":"assistant"}`)
	h.out("threads:1", func(entries []map[string]any) bool { return countLines(entries, "assistant") == 1 })
	// miniredis reports the trim settings as it stores them; the entry list stays small and ordered.
	length, _ := h.redis.XLen(context.Background(), "threads:1:out").Result()
	if length == 0 || length > outStreamMaxLength {
		t.Fatalf("length = %d", length)
	}
}

func TestStartRunnerEntryIsDeleted(t *testing.T) {
	h := newHarness(t)
	h.command("threads:1", `{"type":"start_runner","container":"c1","uid":1001,"cwd":"/workspace","start":`+startLine+`}`)
	waitFor(t, func() bool { return h.spawner.startCount() == 1 })
	waitFor(t, func() bool {
		length, _ := h.redis.XLen(context.Background(), "threads:1:in").Result()
		return length == 0
	})
	entries, _ := h.redis.XRange(context.Background(), "threads:1:in", "-", "+").Result()
	for _, entry := range entries {
		if strings.Contains(entry.Values["command"].(string), "credential") {
			t.Fatal("credential left in the in stream")
		}
	}
}

func TestEveryProcessedEntryIsDeletedAndAcked(t *testing.T) {
	h := newHarness(t)
	h.command("threads:1", `{"type":"start_runner","container":"c1","uid":1001,"cwd":"/workspace","start":{}}`)
	h.command("threads:1", `{"type":"turn","uuid":"u1","text":"hi"}`)
	h.command("threads:1", `not json at all`)
	h.command("threads:1", `{"type":"mystery"}`)
	waitFor(t, func() bool {
		length, _ := h.redis.XLen(context.Background(), "threads:1:in").Result()
		pending, _ := h.redis.XPending(context.Background(), "threads:1:in", groupName).Result()
		return length == 0 && pending.Count == 0
	})
}

func TestStartupDeletesTheSkippedBacklog(t *testing.T) {
	h := newHarness(t, func(h *harness) {
		h.redis.SAdd(context.Background(), "broker:channels", "threads:1")
		h.command("threads:1", `{"type":"start_runner","container":"c1","uid":1001,"cwd":"/workspace","start":{}}`)
		h.command("threads:1", `{"type":"turn","uuid":"old","text":"hi"}`)
	})
	waitFor(t, func() bool {
		length, _ := h.redis.XLen(context.Background(), "threads:1:in").Result()
		return length == 0
	})
	if h.spawner.startCount() != 0 {
		t.Fatal("a skipped command ran")
	}
	// A command written after startup is still processed.
	h.command("threads:1", `{"type":"start_runner","container":"c1","uid":1001,"cwd":"/workspace","start":{}}`)
	waitFor(t, func() bool { return h.spawner.startCount() == 1 })
}

func TestBadJSONCommandIsDeleted(t *testing.T) {
	h := newHarness(t)
	h.command("threads:1", `{garbage`)
	waitFor(t, func() bool {
		length, _ := h.redis.XLen(context.Background(), "threads:1:in").Result()
		return length == 0
	})
	if h.spawner.startCount() != 0 {
		t.Fatal("garbage started a runner")
	}
}

func TestRunChannelAddressedByRunId(t *testing.T) {
	h := newHarness(t)
	h.command("runs:7", `{"type":"start_runner","container":"c1","uid":1001,"cwd":"/workspace","start":`+startLine+`}`)
	h.command("runs:7", `{"type":"turn","uuid":"u1","text":"hi"}`)
	waitFor(t, func() bool {
		process := h.spawner.process(0)
		return process != nil && len(process.stdin.Lines()) == 2
	})
	h.spawner.process(0).Emit(`{"type":"assistant"}`)
	h.out("runs:7", func(entries []map[string]any) bool { return countLines(entries, "assistant") == 1 })
}

// recordingRevoker remembers every placeholder it was asked to revoke.
type recordingRevoker struct {
	mu      sync.Mutex
	revoked []string
}

func (r *recordingRevoker) Revoke(placeholder string) {
	r.mu.Lock()
	defer r.mu.Unlock()
	r.revoked = append(r.revoked, placeholder)
}

func (r *recordingRevoker) list() []string {
	r.mu.Lock()
	defer r.mu.Unlock()
	return append([]string(nil), r.revoked...)
}

// restartedLine starts a broker on a server that holds the given out entries and returns the broker.restarted entry.
func restartedLine(t *testing.T, entries [][2]int, storedGeneration int) map[string]any {
	t.Helper()
	server := miniredis.RunT(t)
	app := appClient(t, server)
	ctx := context.Background()
	app.SAdd(ctx, "broker:channels", "threads:1")
	for _, entry := range entries {
		app.XAdd(ctx, &redis.XAddArgs{Stream: "threads:1:out", Values: map[string]any{"generation": entry[0], "sequence": entry[1], "line": "{}"}})
	}
	if storedGeneration > 0 {
		app.HSet(ctx, "broker:generations", "threads:1", storedGeneration)
	}
	startBroker(t, server, &fakeSpawner{}, &refuseAppends{})
	waitFor(t, func() bool { return app.XLen(ctx, "threads:1:out").Val() == int64(len(entries)+1) })
	return app.XRevRangeN(ctx, "threads:1:out", "+", "-", 1).Val()[0].Values
}

func TestARestartedBrokerContinuesFromTheHighestNumbersNotTheLastEntry(t *testing.T) {
	for name, test := range map[string]struct {
		entries              [][2]int
		storedGeneration     int
		generation, sequence string
	}{
		"a late copy after newer lines":              {[][2]int{{1, 82}, {1, 83}, {1, 21}}, 0, "1", "84"},
		"generation compares first":                  {[][2]int{{2, 5}, {1, 90}}, 0, "2", "91"},
		"lines of an old runner after a new one":     {[][2]int{{4, 100}, {3, 101}, {3, 102}}, 4, "4", "103"},
		"the same lines without a stored generation": {[][2]int{{3, 82}, {3, 83}, {3, 21}}, 0, "3", "84"},
		"two late copies":                            {[][2]int{{1, 82}, {1, 83}, {1, 21}, {1, 21}}, 0, "1", "84"},
	} {
		t.Run(name, func(t *testing.T) {
			last := restartedLine(t, test.entries, test.storedGeneration)
			if last["generation"] != test.generation || last["sequence"] != test.sequence {
				t.Fatalf("restart line %v", last)
			}
		})
	}
}

// outReadProxy counts the reads of out streams and closes the connection of the first ones. A hook cannot
// do this: the broker reads that stream through a client with its own timeout, which carries no hooks.
// go-redis repeats a failed read itself, so many reads are cut for the broker to see an error.
type outReadProxy struct {
	listener net.Listener
	// match is a text the cut read must contain besides "xrevrange".
	match string
	// cuts is how many more reads are cut.
	cuts atomic.Int32
	// reads counts every read of an out stream.
	reads atomic.Int32
	// hang swallows the matching reads without an answer until release.
	hang   atomic.Bool
	hungMu sync.Mutex
	hung   []net.Conn
}

// release ends the hang and closes the connections that waited on it, so their callers see an error at once.
func (p *outReadProxy) release() {
	p.hang.Store(false)
	p.hungMu.Lock()
	defer p.hungMu.Unlock()
	for _, conn := range p.hung {
		_ = conn.Close()
	}
	p.hung = nil
}

func newOutReadProxy(t *testing.T, target, match string, cuts int32) *outReadProxy {
	t.Helper()
	listener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	proxy := &outReadProxy{listener: listener, match: match}
	proxy.cuts.Store(cuts)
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
			go func() { _, _ = io.Copy(client, upstream); _ = client.Close() }()
			go func() {
				defer upstream.Close()
				defer client.Close()
				buffer := make([]byte, 4096)
				for {
					count, err := client.Read(buffer)
					if count > 0 {
						if bytes.Contains(buffer[:count], []byte("xrevrange")) && bytes.Contains(buffer[:count], []byte(":out")) {
							proxy.reads.Add(1)
							if bytes.Contains(buffer[:count], []byte(proxy.match)) {
								if proxy.hang.Load() {
									proxy.hungMu.Lock()
									proxy.hung = append(proxy.hung, client)
									proxy.hungMu.Unlock()
									continue
								}
								if proxy.cuts.Add(-1) >= 0 {
									return
								}
							}
						}
						if _, err := upstream.Write(buffer[:count]); err != nil {
							return
						}
					}
					if err != nil {
						return
					}
				}
			}()
		}
	}()
	return proxy
}

func TestARestartedBrokerNeverContinuesFromZeroAfterAFailedRead(t *testing.T) {
	server := miniredis.RunT(t)
	app := appClient(t, server)
	ctx := context.Background()
	app.SAdd(ctx, "broker:channels", "threads:1")
	app.XAdd(ctx, &redis.XAddArgs{Stream: "threads:1:out", Values: map[string]any{"generation": 2, "sequence": 41, "line": "{}"}})
	proxy := newOutReadProxy(t, server.Addr(), ":out", 8)
	client := newRedisClient(proxy.listener.Addr().String(), "", "")
	logs := &lockedBuffer{}
	runCtx, cancel := context.WithCancel(ctx)
	broker := New(client, &fakeSpawner{}, nil, slog.New(slog.NewTextHandler(logs, nil)))
	done := make(chan struct{})
	go func() { _ = broker.Run(runCtx); close(done) }()
	t.Cleanup(func() {
		cancel()
		<-done
		_ = client.Close()
	})

	waitFor(t, func() bool { return app.XLen(ctx, "threads:1:out").Val() == 2 })
	last := app.XRevRangeN(ctx, "threads:1:out", "+", "-", 1).Val()[0].Values
	if !strings.Contains(strings.Join(logs.Lines(), "\n"), "read channel state failed, retrying") || last["generation"] != "2" || last["sequence"] != "42" {
		t.Fatalf("logs %v, restart line %v", logs.Lines(), last)
	}
}

func TestANormalOutStreamIsRecoveredWithTwoReads(t *testing.T) {
	server := miniredis.RunT(t)
	app := appClient(t, server)
	ctx := context.Background()
	app.SAdd(ctx, "broker:channels", "threads:1")
	for sequence := 1; sequence <= 50; sequence++ {
		app.XAdd(ctx, &redis.XAddArgs{Stream: "threads:1:out", Values: map[string]any{"generation": 1, "sequence": sequence, "line": "{}"}})
	}
	proxy := newOutReadProxy(t, server.Addr(), ":out", 0)
	client := newRedisClient(proxy.listener.Addr().String(), "", "")
	runCtx, cancel := context.WithCancel(ctx)
	broker := New(client, &fakeSpawner{}, nil, slog.New(slog.NewTextHandler(io.Discard, nil)))
	done := make(chan struct{})
	go func() { _ = broker.Run(runCtx); close(done) }()
	t.Cleanup(func() {
		cancel()
		<-done
		_ = client.Close()
	})

	waitFor(t, func() bool { return app.XLen(ctx, "threads:1:out").Val() == 51 })
	last := app.XRevRangeN(ctx, "threads:1:out", "+", "-", 1).Val()[0].Values
	if last["sequence"] != "51" || proxy.reads.Load() > 2 {
		t.Fatalf("restart line %v after %d reads", last, proxy.reads.Load())
	}
}

func TestAChannelWhoseNumbersCannotBeReadDoesNotHoldUpTheOthers(t *testing.T) {
	server := miniredis.RunT(t)
	app := appClient(t, server)
	ctx := context.Background()
	app.SAdd(ctx, "broker:channels", "threads:1", "threads:2")
	app.HSet(ctx, "broker:containers", "threads:1", "c1")
	app.XAdd(ctx, &redis.XAddArgs{Stream: "threads:1:out", Values: map[string]any{"generation": 2, "sequence": 41, "line": "{}"}})
	app.XAdd(ctx, &redis.XAddArgs{Stream: "threads:1:in", Values: map[string]any{"command": fmt.Sprintf(serverStartCommand, "c1")}})
	proxy := newOutReadProxy(t, server.Addr(), "threads:1:out", 1<<30)
	client := newRedisClient(proxy.listener.Addr().String(), "", "")
	spawner := &fakeSpawner{}
	runCtx, cancel := context.WithCancel(ctx)
	broker := New(client, spawner, nil, slog.New(slog.NewTextHandler(io.Discard, nil)))
	done := make(chan struct{})
	go func() { _ = broker.Run(runCtx); close(done) }()
	t.Cleanup(func() {
		cancel()
		<-done
		_ = client.Close()
	})

	// The other channel is announced and served while the first one is not.
	waitFor(t, func() bool { return app.XLen(ctx, "threads:2:out").Val() == 1 })
	app.XAdd(ctx, &redis.XAddArgs{Stream: "threads:2:in", Values: map[string]any{"command": fmt.Sprintf(serverStartCommand, "c2")}})
	waitFor(t, func() bool { return startedCount(spawner) == 1 && slices.Contains(spawner.killAllCalls(), "c1") })
	if app.XLen(ctx, "threads:1:out").Val() != 1 {
		t.Fatal("the channel was announced before its numbers could be read")
	}

	// A command written while the channel is not served is old when it is, like one written before the start.
	app.XAdd(ctx, &redis.XAddArgs{Stream: "threads:1:in", Values: map[string]any{"command": fmt.Sprintf(serverStartCommand, "c1")}})
	proxy.cuts.Store(0)
	waitFor(t, func() bool { return app.XLen(ctx, "threads:1:out").Val() == 2 })
	last := app.XRevRangeN(ctx, "threads:1:out", "+", "-", 1).Val()[0].Values
	if last["line"] != `{"type":"broker.restarted"}` || last["generation"] != "2" || last["sequence"] != "42" {
		t.Fatalf("restart line %v", last)
	}
	if app.XLen(ctx, "threads:1:in").Val() != 0 || startedCount(spawner) != 1 {
		t.Fatal("a command written before the start was not skipped")
	}
}

func TestAChannelWhoseReadHangsHoldsUpNothingElse(t *testing.T) {
	server := miniredis.RunT(t)
	app := appClient(t, server)
	ctx := context.Background()
	app.SAdd(ctx, "broker:channels", "threads:1", "threads:2")
	app.HSet(ctx, "broker:containers", "threads:1", "c1", "threads:2", "c2")
	app.XAdd(ctx, &redis.XAddArgs{Stream: "threads:1:out", Values: map[string]any{"generation": 2, "sequence": 41, "line": "{}"}})
	proxy := newOutReadProxy(t, server.Addr(), "threads:1:out", 0)
	proxy.hang.Store(true)
	client := newRedisClient(proxy.listener.Addr().String(), "", "")
	spawner := &fakeSpawner{}
	runCtx, cancel := context.WithCancel(ctx)
	broker := New(client, spawner, nil, slog.New(slog.NewTextHandler(io.Discard, nil)))
	done := make(chan struct{})
	go func() { _ = broker.Run(runCtx); close(done) }()
	t.Cleanup(func() {
		cancel()
		<-done
		_ = client.Close()
	})

	// The second channel is announced, and by then every container has been cleaned.
	waitFor(t, func() bool { return app.XLen(ctx, "threads:2:out").Val() == 1 })
	if killed := spawner.killAllCalls(); !slices.Contains(killed, "c1") || !slices.Contains(killed, "c2") {
		t.Fatalf("killed runners in %v before the announcement", killed)
	}
	// A channel registered after the start is served, and the heartbeat goes on.
	app.SAdd(ctx, "broker:channels", "threads:3")
	app.XAdd(ctx, &redis.XAddArgs{Stream: "threads:3:in", Values: map[string]any{"command": fmt.Sprintf(serverStartCommand, "c3")}})
	waitFor(t, func() bool { return startedCount(spawner) == 1 })
	first := app.Get(ctx, "broker:alive").Val()
	waitFor(t, func() bool { return app.Get(ctx, "broker:alive").Val() != first })
	if app.XLen(ctx, "threads:1:out").Val() != 1 {
		t.Fatal("the first channel was announced before its numbers could be read")
	}

	proxy.release()
	waitFor(t, func() bool { return app.XLen(ctx, "threads:1:out").Val() == 2 })
	last := app.XRevRangeN(ctx, "threads:1:out", "+", "-", 1).Val()[0].Values
	if last["line"] != `{"type":"broker.restarted"}` || last["generation"] != "2" || last["sequence"] != "42" {
		t.Fatalf("restart line %v", last)
	}
}

func TestTheGenerationIsStoredAtEveryStartAndRemovedWithTheChannel(t *testing.T) {
	h := newHarness(t)
	ctx := context.Background()
	h.command("threads:1", commandStart)
	waitFor(t, func() bool { return h.redis.HGet(ctx, "broker:generations", "threads:1").Val() == "1" })
	h.command("threads:1", commandStart)
	waitFor(t, func() bool { return h.redis.HGet(ctx, "broker:generations", "threads:1").Val() == "2" })
	h.redis.SRem(ctx, "broker:channels", "threads:1")
	waitFor(t, func() bool { return !h.redis.HExists(ctx, "broker:generations", "threads:1").Val() })
}

// failContainerReads fails every HGET of the container hash.
type failContainerReads struct{}

func (failContainerReads) DialHook(next redis.DialHook) redis.DialHook { return next }
func (failContainerReads) ProcessPipelineHook(next redis.ProcessPipelineHook) redis.ProcessPipelineHook {
	return next
}
func (failContainerReads) ProcessHook(next redis.ProcessHook) redis.ProcessHook {
	return func(ctx context.Context, cmd redis.Cmder) error {
		if cmd.Name() == "hget" {
			return io.EOF
		}
		return next(ctx, cmd)
	}
}

func TestStartingFailsWhenAContainerCannotBeRead(t *testing.T) {
	server := miniredis.RunT(t)
	app := appClient(t, server)
	app.SAdd(context.Background(), "broker:channels", "threads:1")
	client := newRedisClient(server.Addr(), "", "")
	client.AddHook(failContainerReads{})
	t.Cleanup(func() { _ = client.Close() })
	broker := New(client, &fakeSpawner{}, nil, slog.New(slog.NewTextHandler(io.Discard, nil)))
	if err := broker.Run(context.Background()); err == nil {
		t.Fatal("Run went on without knowing the containers")
	}
}
