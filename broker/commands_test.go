package main

import (
	"context"
	"log/slog"
	"os"
	"strings"
	"sync/atomic"
	"testing"

	"github.com/alicebob/miniredis/v2"
	"github.com/redis/go-redis/v9"
)

const commandStart = `{"type":"start_runner","container":"c1","uid":1001,"cwd":"/workspace","start":{}}`

// deliverWithoutReply reads the stream as the broker's own consumer and never acknowledges, like a reply lost on the way.
func deliverWithoutReply(t *testing.T, client *redis.Client, channel string, commands ...string) []string {
	t.Helper()
	ctx := context.Background()
	if err := client.XGroupCreateMkStream(ctx, channel+":in", groupName, "0").Err(); err != nil && !strings.Contains(err.Error(), "BUSYGROUP") {
		t.Fatal(err)
	}
	var ids []string
	for _, command := range commands {
		id, err := client.XAdd(ctx, &redis.XAddArgs{Stream: channel + ":in", Values: map[string]any{"command": command}}).Result()
		if err != nil {
			t.Fatal(err)
		}
		ids = append(ids, id)
	}
	hostname, _ := os.Hostname()
	if _, err := client.XReadGroup(ctx, &redis.XReadGroupArgs{Group: groupName, Consumer: hostname, Streams: []string{channel + ":in", ">"}, Count: 10}).Result(); err != nil {
		t.Fatal(err)
	}
	return ids
}

func pendingCount(h *harness, channel string) int64 {
	pending, _ := h.redis.XPending(context.Background(), channel+":in", groupName).Result()
	return pending.Count
}

func TestACommandWhoseReplyWasLostIsHandled(t *testing.T) {
	h := newHarness(t)
	deliverWithoutReply(t, h.redis, "threads:1", commandStart)
	h.redis.SAdd(context.Background(), "broker:channels", "threads:1")
	waitFor(t, func() bool { return h.spawner.startCount() == 1 })
	waitFor(t, func() bool { return pendingCount(h, "threads:1") == 0 })
}

// failOnceWhenArmed fails the first XACK and the first XDEL after arm, so the entry comes back with its fields.
type failOnceWhenArmed struct{ armed, ackFailed, deleteFailed atomic.Bool }

func (f *failOnceWhenArmed) DialHook(next redis.DialHook) redis.DialHook { return next }
func (f *failOnceWhenArmed) ProcessPipelineHook(next redis.ProcessPipelineHook) redis.ProcessPipelineHook {
	return next
}
func (f *failOnceWhenArmed) ProcessHook(next redis.ProcessHook) redis.ProcessHook {
	return func(ctx context.Context, cmd redis.Cmder) error {
		if f.armed.Load() && strings.EqualFold(cmd.Name(), "xack") && f.ackFailed.CompareAndSwap(false, true) {
			return context.DeadlineExceeded
		}
		if f.armed.Load() && strings.EqualFold(cmd.Name(), "xdel") && f.deleteFailed.CompareAndSwap(false, true) {
			return context.DeadlineExceeded
		}
		return next(ctx, cmd)
	}
}

func TestACommandThatCouldNotBeAcknowledgedIsNotHandledTwice(t *testing.T) {
	hook := &failOnceWhenArmed{}
	h := newHarness(t, func(h *harness) { h.redis.AddHook(hook) })
	h.command("threads:1", commandStart)
	waitFor(t, func() bool {
		length, _ := h.redis.XLen(context.Background(), "threads:1:in").Result()
		return h.spawner.startCount() == 1 && length == 0
	})
	hook.armed.Store(true)
	h.command("threads:1", `{"type":"turn","uuid":"u1","text":"hi"}`)
	waitFor(t, func() bool {
		length, _ := h.redis.XLen(context.Background(), "threads:1:in").Result()
		return hook.ackFailed.Load() && hook.deleteFailed.Load() && length == 0 && pendingCount(h, "threads:1") == 0
	})
	if lines := h.spawner.process(0).stdin.Lines(); len(lines) != 2 || strings.Count(strings.Join(lines, "\n"), `"u1"`) != 1 {
		t.Fatalf("stdin lines = %v", lines)
	}
}

func TestAPendingEntryWithoutFieldsIsOnlyAcknowledged(t *testing.T) {
	h := newHarness(t)
	ids := deliverWithoutReply(t, h.redis, "threads:1", commandStart)
	logs := &lockedBuffer{}
	b := New(h.redis, h.spawner, nil, slog.New(slog.NewTextHandler(logs, nil)))
	b.process(context.Background(), &channelState{name: "threads:1"}, []redis.XMessage{{ID: ids[0]}}, map[string]bool{})
	if pendingCount(h, "threads:1") != 0 {
		t.Fatal("entry still pending")
	}
	if h.spawner.startCount() != 0 || strings.Contains(strings.Join(logs.Lines(), "\n"), "bad command") {
		t.Fatal("a fieldless entry was handled or warned about")
	}
}

func TestEntriesAfterTheStopSignalAreNotHandled(t *testing.T) {
	h := newHarness(t)
	b := New(h.redis, h.spawner, nil, slog.New(slog.NewTextHandler(&lockedBuffer{}, nil)))
	ctx, cancel := context.WithCancel(context.Background())
	cancel()
	messages := []redis.XMessage{{ID: "1-0", Values: map[string]any{"command": commandStart}}, {ID: "2-0", Values: map[string]any{"command": commandStart}}}
	b.process(ctx, &channelState{name: "threads:1"}, messages, map[string]bool{})
	if h.spawner.startCount() != 0 {
		t.Fatal("an entry was handled after the stop signal")
	}
}

func TestARestartedBrokerReplaysNothing(t *testing.T) {
	h := newHarness(t, func(h *harness) {
		h.redis.SAdd(context.Background(), "broker:channels", "threads:1")
		deliverWithoutReply(t, h.redis, "threads:1", commandStart)
	})
	waitFor(t, func() bool { return pendingCount(h, "threads:1") == 0 })
	if h.spawner.startCount() != 0 {
		t.Fatal("an old command ran")
	}
}

func TestTheContainerIsWrittenAfterTheStopSignal(t *testing.T) {
	server := miniredis.RunT(t)
	client := newRedisClient(server.Addr(), "", "")
	t.Cleanup(func() { _ = client.Close() })
	b := New(client, &fakeSpawner{}, nil, slog.New(slog.NewTextHandler(&lockedBuffer{}, nil)))
	ctx, cancel := context.WithCancel(context.Background())
	cancel()
	b.startRunner(ctx, &channelState{name: "threads:1"}, command{Container: "c1", Start: []byte(`{}`)})
	if got := server.HGet("broker:containers", "threads:1"); got != "c1" {
		t.Fatalf("container = %q", got)
	}
}
