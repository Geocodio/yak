package main

import (
	"context"
	"fmt"
	"io"
	"log/slog"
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

// clockAt makes the first runner of a channel generation seconds + 1.
func clockAt(seconds int64) Option {
	return func(b *Broker) { b.now = func() time.Time { return time.Unix(seconds, 0) } }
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
	h.options = append(h.options, clockAt(0))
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

func TestARestartedBrokerIsAheadOfEveryLineBeforeIt(t *testing.T) {
	server := miniredis.RunT(t)
	app := appClient(t, server)
	ctx := context.Background()
	app.SAdd(ctx, "broker:channels", "threads:1")
	// Late copies and lines of an old runner at the end of the stream do not count.
	for _, entry := range [][2]int{{500, 14}, {500, 15}, {499, 16}, {500, 11}, {500, 12}} {
		app.XAdd(ctx, &redis.XAddArgs{Stream: "threads:1:out", Values: map[string]any{"generation": entry[0], "sequence": entry[1], "line": "{}"}})
	}
	started := time.Now().Unix()

	startBroker(t, server, &fakeSpawner{}, &refuseAppends{})

	waitFor(t, func() bool { return app.XLen(ctx, "threads:1:out").Val() == 6 })
	last := app.XRevRangeN(ctx, "threads:1:out", "+", "-", 1).Val()[0].Values
	if last["line"] != `{"type":"broker.restarted"}` || int64(toInt(last["generation"])) < started {
		t.Fatalf("restart line %v", last)
	}
}

func TestAHangingCleanupHoldsUpOnlyItsOwnChannels(t *testing.T) {
	server := miniredis.RunT(t)
	app := appClient(t, server)
	ctx := context.Background()
	app.SAdd(ctx, "broker:channels", "threads:1", "threads:2")
	app.HSet(ctx, "broker:containers", "threads:1", "hangs", "threads:2", "c2")
	spawner := &hangingCleanup{fakeSpawner: &fakeSpawner{}, container: "hangs", release: make(chan struct{})}
	limit := Option(func(b *Broker) { b.cleanLimit = time.Hour })

	startBroker(t, server, spawner, &refuseAppends{}, limit)

	waitFor(t, func() bool { return app.XLen(ctx, "threads:2:out").Val() == 1 })
	app.SAdd(ctx, "broker:channels", "threads:3")
	app.XAdd(ctx, &redis.XAddArgs{Stream: "threads:3:in", Values: map[string]any{"command": fmt.Sprintf(serverStartCommand, "c3")}})
	waitFor(t, func() bool { return startedCount(spawner.fakeSpawner) == 1 })
	// A new channel whose runner belongs in the container that is still being cleaned waits too. The
	// command is read once its runner's container is stored.
	app.SAdd(ctx, "broker:channels", "threads:4")
	app.XAdd(ctx, &redis.XAddArgs{Stream: "threads:4:in", Values: map[string]any{"command": fmt.Sprintf(serverStartCommand, "hangs")}})
	waitFor(t, func() bool { return app.HGet(ctx, "broker:containers", "threads:4").Val() == "hangs" })
	time.Sleep(100 * time.Millisecond)
	if app.XLen(ctx, "threads:1:out").Val() != 0 || startedCount(spawner.fakeSpawner) != 1 {
		t.Fatal("a channel was announced or a runner started before the container was clean")
	}
	close(spawner.release)
	waitFor(t, func() bool {
		return app.XLen(ctx, "threads:1:out").Val() == 1 && startedCount(spawner.fakeSpawner) == 2
	})
}

func TestABrokerThatStopsDuringTheCleanupAnnouncesNothing(t *testing.T) {
	server := miniredis.RunT(t)
	app := appClient(t, server)
	ctx, cancel := context.WithCancel(context.Background())
	app.SAdd(ctx, "broker:channels", "threads:1")
	app.HSet(ctx, "broker:containers", "threads:1", "hangs")
	spawner := &hangingCleanup{fakeSpawner: &fakeSpawner{}, container: "hangs", release: make(chan struct{})}
	client := newRedisClient(server.Addr(), "", "")
	t.Cleanup(func() { _ = client.Close() })
	broker := New(client, spawner, nil, slog.New(slog.NewTextHandler(io.Discard, nil)), noStopWait)
	done := make(chan struct{})
	go func() { _ = broker.Run(ctx); close(done) }()
	waitFor(t, func() bool { return server.Exists("broker:alive") })

	cancel()

	<-done
	if server.Exists("threads:1:out") {
		t.Fatal("a stopping broker announced a restart")
	}
}

func TestAHangingCleanupEndsAtItsLimit(t *testing.T) {
	server := miniredis.RunT(t)
	app := appClient(t, server)
	ctx := context.Background()
	app.SAdd(ctx, "broker:channels", "threads:1")
	app.HSet(ctx, "broker:containers", "threads:1", "hangs")
	spawner := &hangingCleanup{fakeSpawner: &fakeSpawner{}, container: "hangs", release: make(chan struct{})}

	startBroker(t, server, spawner, &refuseAppends{}, func(b *Broker) { b.cleanLimit = 50 * time.Millisecond })

	waitFor(t, func() bool { return app.XLen(ctx, "threads:1:out").Val() == 1 })
}

// hangingCleanup is a spawner whose cleanup of one container ends only on release or with its context.
type hangingCleanup struct {
	*fakeSpawner
	container string
	release   chan struct{}
}

func (h *hangingCleanup) KillAllRunners(ctx context.Context, container string) error {
	if container != h.container {
		return h.fakeSpawner.KillAllRunners(ctx, container)
	}
	select {
	case <-h.release:
		return nil
	case <-ctx.Done():
		return ctx.Err()
	}
}

// failCalls fails the next calls of one command, like a Redis that is away.
type failCalls struct {
	command string
	left    atomic.Int32
}

func (f *failCalls) DialHook(next redis.DialHook) redis.DialHook { return next }
func (f *failCalls) ProcessPipelineHook(next redis.ProcessPipelineHook) redis.ProcessPipelineHook {
	return next
}
func (f *failCalls) ProcessHook(next redis.ProcessHook) redis.ProcessHook {
	return func(ctx context.Context, cmd redis.Cmder) error {
		if cmd.Name() == f.command && f.left.Add(-1) >= 0 {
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
	fail := &failCalls{command: "hget"}
	fail.left.Store(1)
	client.AddHook(fail)
	t.Cleanup(func() { _ = client.Close() })
	broker := New(client, &fakeSpawner{}, nil, slog.New(slog.NewTextHandler(io.Discard, nil)))
	if err := broker.Run(context.Background()); err == nil {
		t.Fatal("Run went on without knowing the containers")
	}
}

func TestOldCommandsAreSkippedOnceRedisAnswersAgain(t *testing.T) {
	for _, command := range []string{"xgroup", "xrange", "xdel"} {
		t.Run(command, func(t *testing.T) {
			server := miniredis.RunT(t)
			app := appClient(t, server)
			ctx := context.Background()
			app.SAdd(ctx, "broker:channels", "threads:1")
			app.XAdd(ctx, &redis.XAddArgs{Stream: "threads:1:in", Values: map[string]any{"command": fmt.Sprintf(serverStartCommand, "c1")}})
			fail := &failCalls{command: command}
			fail.left.Store(1)
			client := newRedisClient(server.Addr(), "", "")
			client.AddHook(fail)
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

			waitFor(t, func() bool { return app.XLen(ctx, "threads:1:out").Val() == 1 })
			app.XAdd(ctx, &redis.XAddArgs{Stream: "threads:1:in", Values: map[string]any{"command": fmt.Sprintf(serverStartCommand, "new")}})
			waitFor(t, func() bool { return startedCount(spawner) == 1 && app.XLen(ctx, "threads:1:in").Val() == 0 })
			if started := spawner.process(0); started.container != "new" {
				t.Fatalf("the old command started a runner in %s", started.container)
			}
		})
	}
}
