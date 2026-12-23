package main

import (
	"context"
	"fmt"
	"io"
	"log/slog"
	"testing"
	"time"

	"github.com/alicebob/miniredis/v2"
	"github.com/redis/go-redis/v9"
)

// outageBroker runs a broker with one started runner and returns the pieces a test needs.
func outageBroker(t *testing.T) (*miniredis.Miniredis, *Broker, *fakeSpawner, *channelState, context.CancelFunc, chan struct{}) {
	t.Helper()
	server := miniredis.RunT(t)
	client := redis.NewClient(&redis.Options{Addr: server.Addr()})
	t.Cleanup(func() { _ = client.Close() })
	spawner := &fakeSpawner{}
	broker := New(client, spawner, nil, slog.New(slog.NewTextHandler(io.Discard, nil)))
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan struct{})
	go func() { _ = broker.Run(ctx); close(done) }()
	t.Cleanup(func() {
		cancel()
		<-done
	})
	waitFor(t, func() bool { return server.Exists("broker:alive") })
	client.SAdd(ctx, "broker:channels", "threads:1")
	client.XAdd(ctx, &redis.XAddArgs{Stream: "threads:1:in", Values: map[string]any{"command": fmt.Sprintf(serverStartCommand, "c1")}})
	waitFor(t, func() bool { return startedCount(spawner) == 1 })
	waitFor(t, func() bool { return server.Exists("threads:1:out") })
	broker.mu.Lock()
	state := broker.channels["threads:1"]
	broker.mu.Unlock()
	return server, broker, spawner, state, cancel, done
}

func TestLinesWrittenDuringAnOutageArriveInOrder(t *testing.T) {
	server, _, spawner, _, _, _ := outageBroker(t)
	server.Close()
	go func() {
		for i := 0; i < 50; i++ {
			spawner.process(0).Emit(fmt.Sprintf("line-%d", i))
		}
	}()
	time.Sleep(time.Second)
	if err := server.Restart(); err != nil {
		t.Fatal(err)
	}
	client := redis.NewClient(&redis.Options{Addr: server.Addr()})
	defer client.Close()
	var lines []string
	var sequences []int
	waitFor(t, func() bool {
		lines, sequences = nil, nil
		entries, _ := client.XRange(context.Background(), "threads:1:out", "-", "+").Result()
		for _, entry := range entries {
			if line, _ := entry.Values["line"].(string); len(line) > 5 && line[:5] == "line-" {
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
	server, broker, spawner, state, _, _ := outageBroker(t)
	server.Close()
	spawner.process(0).Emit("stuck")
	time.Sleep(200 * time.Millisecond)
	done := make(chan struct{})
	go func() { broker.kill(context.Background(), state); close(done) }()
	select {
	case <-done:
	case <-time.After(2 * time.Second):
		t.Fatal("kill waited for Redis")
	}
	if len(spawner.killRunnerCalls()) == 0 {
		t.Fatal("runner was not killed")
	}
}

func TestBrokerStopsDuringAnOutage(t *testing.T) {
	server, _, spawner, _, cancel, done := outageBroker(t)
	server.Close()
	spawner.process(0).Emit("stuck")
	time.Sleep(200 * time.Millisecond)
	cancel()
	select {
	case <-done:
	case <-time.After(10 * time.Second):
		t.Fatal("Run did not return")
	}
}

func TestAppendWorksWithoutRun(t *testing.T) {
	server := miniredis.RunT(t)
	client := redis.NewClient(&redis.Options{Addr: server.Addr()})
	defer client.Close()
	broker := New(client, &fakeSpawner{}, nil, slog.New(slog.NewTextHandler(io.Discard, nil)))
	if err := broker.appendUntilTaken("s", map[string]any{"line": "x"}); err != nil {
		t.Fatal(err)
	}
}

func TestPermanentErrorDropsTheLineAndGoesOn(t *testing.T) {
	server := miniredis.RunT(t)
	client := redis.NewClient(&redis.Options{Addr: server.Addr()})
	defer client.Close()
	for message, want := range map[string]bool{
		"NOPERM no permissions": false, "WRONGTYPE wrong kind": false,
		"LOADING loading": true, "OOM out of memory": true, "READONLY replica": true,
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
