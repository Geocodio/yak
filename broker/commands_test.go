package main

import (
	"context"
	"log/slog"
	"os"
	"strings"
	"sync/atomic"
	"testing"
	"time"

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

// failFirstAck makes the first XACK fail with a network-like error.
type failFirstAck struct{ failed atomic.Bool }

func (f *failFirstAck) DialHook(next redis.DialHook) redis.DialHook { return next }
func (f *failFirstAck) ProcessPipelineHook(next redis.ProcessPipelineHook) redis.ProcessPipelineHook {
	return next
}
func (f *failFirstAck) ProcessHook(next redis.ProcessHook) redis.ProcessHook {
	return func(ctx context.Context, cmd redis.Cmder) error {
		if strings.EqualFold(cmd.Name(), "xack") && f.failed.CompareAndSwap(false, true) {
			return context.DeadlineExceeded
		}
		return next(ctx, cmd)
	}
}

func TestACommandThatCouldNotBeAcknowledgedIsNotHandledTwice(t *testing.T) {
	h := newHarness(t, func(h *harness) { h.redis.AddHook(&failFirstAck{}) })
	h.command("threads:1", commandStart)
	waitFor(t, func() bool { return h.spawner.startCount() == 1 })
	h.command("threads:1", `{"type":"turn","uuid":"u1","text":"hi"}`)
	waitFor(t, func() bool {
		length, _ := h.redis.XLen(context.Background(), "threads:1:in").Result()
		return length == 0 && pendingCount(h, "threads:1") == 0
	})
	time.Sleep(1500 * time.Millisecond)
	if lines := h.spawner.process(0).stdin.Lines(); len(lines) != 2 {
		t.Fatalf("stdin lines = %v", lines)
	}
}

func TestADeletedPendingEntryIsOnlyAcknowledged(t *testing.T) {
	h := newHarness(t)
	ids := deliverWithoutReply(t, h.redis, "threads:1", commandStart)
	h.redis.XDel(context.Background(), "threads:1:in", ids[0])
	h.redis.SAdd(context.Background(), "broker:channels", "threads:1")
	waitFor(t, func() bool { return pendingCount(h, "threads:1") == 0 })
	if h.spawner.startCount() != 0 || strings.Contains(strings.Join(h.logs.Lines(), "\n"), "bad command") {
		t.Fatal("a deleted entry was handled or warned about")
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
