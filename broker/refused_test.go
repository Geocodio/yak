package main

import (
	"context"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"slices"
	"strings"
	"sync/atomic"
	"testing"

	"github.com/alicebob/miniredis/v2"
	"github.com/alicebob/miniredis/v2/server"
	"github.com/redis/go-redis/v9"
)

// refuseAppends answers every XADD like a full Redis while on is set. Other commands go through. It sits in
// the server, because a go-redis hook does not see calls made through WithTimeout.
type refuseAppends struct {
	on      atomic.Bool
	refused atomic.Int32
}

func (r *refuseAppends) install(redisServer *miniredis.Miniredis) {
	redisServer.Server().SetPreHook(func(peer *server.Peer, command string, _ ...string) bool {
		if !r.on.Load() || !strings.EqualFold(command, "xadd") {
			return false
		}
		r.refused.Add(1)
		peer.WriteError("OOM command not allowed when used memory > 'maxmemory'.")
		return true
	})
}

// startBroker runs a broker whose appends can be refused, and stops it on cleanup.
func startBroker(t *testing.T, redisServer *miniredis.Miniredis, spawner Spawner, refuse *refuseAppends, options ...Option) {
	t.Helper()
	client := newRedisClient(redisServer.Addr(), "", "")
	refuse.install(redisServer)
	ctx, cancel := context.WithCancel(context.Background())
	broker := New(client, spawner, nil, slog.New(slog.NewTextHandler(io.Discard, nil)), options...)
	done := make(chan struct{})
	go func() { _ = broker.Run(ctx); close(done) }()
	t.Cleanup(func() {
		cancel()
		<-done
		_ = client.Close()
	})
}

func appClient(t *testing.T, redisServer *miniredis.Miniredis) *redis.Client {
	t.Helper()
	client := redis.NewClient(&redis.Options{Addr: redisServer.Addr()})
	t.Cleanup(func() { _ = client.Close() })
	return client
}

func TestStartupCleansEveryContainerWhileRedisRefusesWrites(t *testing.T) {
	server := miniredis.RunT(t)
	app := appClient(t, server)
	ctx := context.Background()
	app.SAdd(ctx, "broker:channels", "threads:1", "threads:2")
	app.HSet(ctx, "broker:containers", "threads:1", "c1", "threads:2", "c2")
	refuse, spawner := &refuseAppends{}, &fakeSpawner{}
	refuse.on.Store(true)

	startBroker(t, server, spawner, refuse)

	waitFor(t, func() bool {
		killed := spawner.killAllCalls()
		return slices.Contains(killed, "c1") && slices.Contains(killed, "c2")
	})
	waitFor(t, func() bool { return refuse.refused.Load() >= 2 })
}

func TestARemovedChannelLeavesNoStreamWhileRedisRefusesWrites(t *testing.T) {
	server := miniredis.RunT(t)
	app := appClient(t, server)
	ctx := context.Background()
	refuse, spawner := &refuseAppends{}, &fakeSpawner{}
	startBroker(t, server, spawner, refuse)
	waitFor(t, func() bool { return server.Exists("broker:alive") })
	app.SAdd(ctx, "broker:channels", "threads:1")
	app.XAdd(ctx, &redis.XAddArgs{Stream: "threads:1:in", Values: map[string]any{"command": fmt.Sprintf(serverStartCommand, "c1")}})
	waitFor(t, func() bool { return startedCount(spawner) == 1 && app.Exists(ctx, "threads:1:out").Val() == 1 })

	refuse.on.Store(true)
	spawner.process(0).Emit("a line that Redis refuses")
	waitFor(t, func() bool { return refuse.refused.Load() > 0 })
	app.SRem(ctx, "broker:channels", "threads:1")

	// The entry of the container goes last, so the broker has forgotten the channel when it is gone.
	waitFor(t, func() bool { return errors.Is(app.HGet(ctx, "broker:containers", "threads:1").Err(), redis.Nil) })
	if app.Exists(ctx, "threads:1:in", "threads:1:out").Val() != 0 {
		t.Fatal("the streams of a removed channel are still there")
	}
}

func TestARestartedRunnerBrokerRecoversOnlyItsOwnChannels(t *testing.T) {
	server := miniredis.RunT(t)
	app := appClient(t, server)
	ctx := context.Background()
	app.SAdd(ctx, "broker:channels", "threads:1")
	app.HSet(ctx, "broker:containers", "threads:1", "on-main")
	app.SAdd(ctx, "broker:channels@runner-1", "threads:2")
	app.HSet(ctx, "broker:containers@runner-1", "threads:2", "on-runner")
	app.XAdd(ctx, &redis.XAddArgs{Stream: "threads:2:out@runner-1", Values: map[string]any{"generation": 3, "sequence": 7, "line": "{}"}})
	spawner := &fakeSpawner{}

	startBroker(t, server, spawner, &refuseAppends{}, WithServer("runner-1"), clockAt(9))

	waitFor(t, func() bool { return app.XLen(ctx, "threads:2:out@runner-1").Val() == 2 })
	last := app.XRevRangeN(ctx, "threads:2:out@runner-1", "+", "-", 1).Val()[0].Values
	if last["line"] != `{"type":"broker.restarted"}` || last["generation"] != "9" || last["sequence"] != "9001" {
		t.Fatalf("restart line %v", last)
	}
	if killed := spawner.killAllCalls(); !slices.Equal(killed, []string{"on-runner"}) {
		t.Fatalf("killed runners in %v", killed)
	}
	if app.Exists(ctx, "threads:1:out").Val() != 0 {
		t.Fatal("wrote to a channel of the main server")
	}
}
