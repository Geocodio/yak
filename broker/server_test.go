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

func startedCount(s *fakeSpawner) int {
	s.mu.Lock()
	defer s.mu.Unlock()
	return len(s.started)
}

// runBrokerOn runs a broker on the shared Redis and waits for Run to return on cleanup.
func runBrokerOn(t *testing.T, addr string, spawner *fakeSpawner, options ...Option) {
	t.Helper()
	client := redis.NewClient(&redis.Options{Addr: addr})
	ctx, cancel := context.WithCancel(context.Background())
	broker := New(client, spawner, nil, slog.New(slog.NewTextHandler(io.Discard, nil)), append(options, clockAt(0))...)
	done := make(chan struct{})
	go func() { _ = broker.Run(ctx); close(done) }()
	t.Cleanup(func() {
		cancel()
		select {
		case <-done:
		case <-time.After(5 * time.Second):
			t.Error("broker did not stop")
		}
		_ = client.Close()
	})
}

const serverStartCommand = `{"type":"start_runner","container":"%s","uid":1001,"cwd":"/workspace","start":{}}`

func twoBrokers(t *testing.T) (*redis.Client, *fakeSpawner, *fakeSpawner) {
	t.Helper()
	server := miniredis.RunT(t)
	client := redis.NewClient(&redis.Options{Addr: server.Addr()})
	t.Cleanup(func() { _ = client.Close() })
	onMain, onRunner := &fakeSpawner{}, &fakeSpawner{}
	runBrokerOn(t, server.Addr(), onMain)
	runBrokerOn(t, server.Addr(), onRunner, WithServer("runner-1"))
	waitFor(t, func() bool {
		return client.Exists(context.Background(), "broker:alive", "broker:alive@runner-1").Val() == 2
	})
	return client, onMain, onRunner
}

func TestBrokerServesOnlyItsServersChannels(t *testing.T) {
	ctx := context.Background()
	client, onMain, onRunner := twoBrokers(t)
	client.SAdd(ctx, "broker:channels", "threads:1")
	client.XAdd(ctx, &redis.XAddArgs{Stream: "threads:1:in", Values: map[string]any{"command": fmt.Sprintf(serverStartCommand, "c1")}})

	waitFor(t, func() bool { return startedCount(onMain) == 1 })
	time.Sleep(200 * time.Millisecond)
	if startedCount(onRunner) != 0 {
		t.Fatalf("runner server started %d", startedCount(onRunner))
	}
	if client.Exists(ctx, "broker:alive", "broker:alive@runner-1").Val() != 2 {
		t.Fatal("both heartbeats must exist")
	}
}

func TestChannelMovesToAnotherServerAndSharesNoStream(t *testing.T) {
	ctx := context.Background()
	client, onMain, onRunner := twoBrokers(t)
	client.SAdd(ctx, "broker:channels", "threads:1")
	client.XAdd(ctx, &redis.XAddArgs{Stream: "threads:1:in", Values: map[string]any{"command": fmt.Sprintf(serverStartCommand, "c1")}})
	waitFor(t, func() bool { return startedCount(onMain) == 1 })

	_, err := client.TxPipelined(ctx, func(p redis.Pipeliner) error {
		p.SRem(ctx, "broker:channels", "threads:1")
		p.SAdd(ctx, "broker:channels@runner-1", "threads:1")
		p.XAdd(ctx, &redis.XAddArgs{Stream: "threads:1:in@runner-1", Values: map[string]any{"command": fmt.Sprintf(serverStartCommand, "c2")}})
		return nil
	})
	if err != nil {
		t.Fatal(err)
	}

	waitFor(t, func() bool { return startedCount(onRunner) == 1 })
	waitFor(t, func() bool { return client.Exists(ctx, "threads:1:in", "threads:1:out").Val() == 0 })
	out, _ := client.XRange(ctx, "threads:1:out@runner-1", "-", "+").Result()
	if len(out) != 1 || fmt.Sprint(out[0].Values["generation"]) != "1" || startedCount(onMain) != 1 {
		t.Fatalf("new stream %v, starts on main %d", out, startedCount(onMain))
	}
}
