package main

import (
	"context"
	"encoding/json"
	"io"
	"log/slog"
	"os"
	"path/filepath"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"github.com/alicebob/miniredis/v2"
	"github.com/redis/go-redis/v9"
)

func writeHostFiles(t *testing.T, withArcstats bool) hostFiles {
	t.Helper()
	root := t.TempDir()
	put := func(name, content string) {
		path := filepath.Join(root, name)
		if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(path, []byte(content), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	put("proc/meminfo", "MemTotal:        1000 kB\nMemFree: 10 kB\nMemAvailable:    400 kB\n")
	put("proc/loadavg", "12.50 11.00 10.00 3/900 1\n")
	put("proc/cpuinfo", "processor\t: 0\nmodel name\t: x\n\nprocessor\t: 1\nmodel name\t: x\n")
	if withArcstats {
		put("proc/spl/kstat/zfs/arcstats", "name type data\nc_min 4 51200\nsize 4 153600\n")
	}
	return hostFiles{root: root}
}

func TestHostFilesReadAddsTheZFSCacheAboveItsMinimum(t *testing.T) {
	got, err := writeHostFiles(t, true).read(time.Unix(100, 0))
	if err != nil {
		t.Fatal(err)
	}
	want := hostReading{At: 100, MemoryTotal: 1024000, MemoryAvailable: 409600 + 102400, Load1: 12.5, CPUThreads: 2}
	if got != want {
		t.Fatalf("got %+v, want %+v", got, want)
	}
}

func TestHostFilesReadWithoutArcstatsIsPlainMemAvailable(t *testing.T) {
	got, err := writeHostFiles(t, false).read(time.Unix(100, 0))
	if err != nil || got.MemoryAvailable != 409600 {
		t.Fatalf("got %+v, %v", got, err)
	}
}

func TestHostFilesReadFailsOnMissingOrOddFiles(t *testing.T) {
	for name, content := range map[string]string{
		"proc/meminfo": "MemTotal: 1000 kB\n",
		"proc/loadavg": "busy\n",
		"proc/cpuinfo": "model name : x\n",
	} {
		files := writeHostFiles(t, false)
		if err := os.WriteFile(filepath.Join(files.root, name), []byte(content), 0o644); err != nil {
			t.Fatal(err)
		}
		if _, err := files.read(time.Unix(100, 0)); err == nil {
			t.Errorf("%s: want an error", name)
		}
		if err := os.Remove(filepath.Join(files.root, name)); err != nil {
			t.Fatal(err)
		}
		if _, err := files.read(time.Unix(100, 0)); err == nil {
			t.Errorf("%s missing: want an error", name)
		}
	}
}

func hostBroker(t *testing.T, options ...Option) (*Broker, *redis.Client) {
	t.Helper()
	server := miniredis.RunT(t)
	client := redis.NewClient(&redis.Options{Addr: server.Addr()})
	t.Cleanup(func() { _ = client.Close() })
	b := New(client, &fakeSpawner{}, nil, slog.New(slog.NewTextHandler(io.Discard, nil)), options...)
	b.hostEvery, b.hostExpiry, b.poolEvery, b.poolLimit = 10*time.Millisecond, time.Minute, 10*time.Millisecond, 50*time.Millisecond
	return b, client
}

func runPublisher(t *testing.T, b *Broker, files hostFiles, pool func(context.Context) (int64, int64, error)) {
	t.Helper()
	ctx, cancel := context.WithCancel(context.Background())
	b.wg.Add(1)
	go func() { defer b.wg.Done(); b.publishHostReadings(ctx, files, pool) }()
	t.Cleanup(func() {
		cancel()
		b.wg.Wait()
	})
}

func readHostKey(t *testing.T, client *redis.Client, key string) map[string]any {
	t.Helper()
	var raw string
	waitFor(t, func() bool {
		var err error
		raw, err = client.Get(context.Background(), key).Result()
		return err == nil
	})
	var fields map[string]any
	if err := json.Unmarshal([]byte(raw), &fields); err != nil {
		t.Fatal(err)
	}
	return fields
}

func TestPublishHostReadingsWritesJSONWithPool(t *testing.T) {
	b, client := hostBroker(t, WithServer("runner-1"))
	runPublisher(t, b, writeHostFiles(t, false), func(context.Context) (int64, int64, error) { return 5, 9, nil })
	waitFor(t, func() bool {
		raw, _ := client.Get(context.Background(), "broker:host@runner-1").Result()
		return strings.Contains(raw, `"pool_used":5`)
	})
	fields := readHostKey(t, client, "broker:host@runner-1")
	if fields["memory_total"] != float64(1024000) || fields["load1"] != 12.5 || fields["cpu_threads"] != float64(2) || fields["pool_total"] != float64(9) {
		t.Fatalf("got %v", fields)
	}
	if ttl := client.TTL(context.Background(), "broker:host@runner-1").Val(); ttl <= 0 {
		t.Fatalf("ttl %v", ttl)
	}
}

func TestHangingPoolReadDoesNotStopReadings(t *testing.T) {
	b, client := hostBroker(t, WithServer("runner-1"))
	var calls atomic.Int32
	runPublisher(t, b, writeHostFiles(t, false), func(ctx context.Context) (int64, int64, error) {
		calls.Add(1)
		<-ctx.Done()
		return 0, 0, ctx.Err()
	})
	first := readHostKey(t, client, "broker:host@runner-1")
	if first["pool_used"] != nil || first["pool_total"] != nil {
		t.Fatalf("pool must be null, got %v", first)
	}
	// Only the time limit of a read ends it, so a second call proves that limit.
	waitFor(t, func() bool { return calls.Load() >= 2 })
}

func TestARunnerBrokerPublishesItsHost(t *testing.T) {
	if _, err := os.Stat("/proc/meminfo"); err != nil {
		t.Skip("needs /proc")
	}
	server := miniredis.RunT(t)
	client := redis.NewClient(&redis.Options{Addr: server.Addr()})
	t.Cleanup(func() { _ = client.Close() })
	runBrokerOn(t, server.Addr(), &fakeSpawner{}, WithServer("runner-1"))
	if fields := readHostKey(t, client, "broker:host@runner-1"); fields["memory_total"] == float64(0) || fields["cpu_threads"] == float64(0) {
		t.Fatalf("got %v", fields)
	}
}

func TestFailedPoolReadKeepsTheLastGoodValue(t *testing.T) {
	b, client := hostBroker(t, WithServer("runner-1"))
	var calls atomic.Int32
	runPublisher(t, b, writeHostFiles(t, false), func(context.Context) (int64, int64, error) {
		if calls.Add(1) == 1 {
			return 5, 9, nil
		}
		return 0, 0, io.ErrUnexpectedEOF
	})
	waitFor(t, func() bool {
		raw, _ := client.Get(context.Background(), "broker:host@runner-1").Result()
		return strings.Contains(raw, `"pool_used":5`)
	})
	// The third call starts after the second one's failure was handled, and only a newer reading shows its effect.
	waitFor(t, func() bool { return calls.Load() >= 3 })
	client.Del(context.Background(), "broker:host@runner-1")
	if fields := readHostKey(t, client, "broker:host@runner-1"); fields["pool_used"] != float64(5) {
		t.Fatalf("got %v", fields)
	}
}

func TestMissingProcFileWritesNoReading(t *testing.T) {
	b, client := hostBroker(t, WithServer("runner-1"))
	files := writeHostFiles(t, false)
	_ = os.Remove(filepath.Join(files.root, "proc/loadavg"))
	runPublisher(t, b, files, func(context.Context) (int64, int64, error) { return 0, 0, io.EOF })
	time.Sleep(100 * time.Millisecond)
	if client.Exists(context.Background(), "broker:host@runner-1").Val() != 0 {
		t.Fatal("no reading expected")
	}
}

func TestBrokerWithoutServerNameWritesNoHostKey(t *testing.T) {
	server := miniredis.RunT(t)
	client := redis.NewClient(&redis.Options{Addr: server.Addr()})
	t.Cleanup(func() { _ = client.Close() })
	runBrokerOn(t, server.Addr(), &fakeSpawner{})
	waitFor(t, func() bool { return client.Exists(context.Background(), "broker:alive").Val() == 1 })
	time.Sleep(100 * time.Millisecond)
	if keys := client.Keys(context.Background(), "broker:host*").Val(); len(keys) != 0 {
		t.Fatalf("got %v", keys)
	}
}

func TestPoolMemoryReportsAGoodValueForFiveMinutes(t *testing.T) {
	var memory poolMemory
	start := time.Unix(1000, 0)
	var empty hostReading
	memory.fill(&empty, start)
	if empty.PoolUsed != nil || empty.PoolTotal != nil {
		t.Fatal("a pool never read must be null")
	}
	memory.store(5, 9, start)
	for age, wantSet := range map[time.Duration]bool{5 * time.Minute: true, 5*time.Minute + time.Second: false} {
		var reading hostReading
		memory.fill(&reading, start.Add(age))
		if (reading.PoolUsed != nil && reading.PoolTotal != nil) != wantSet || (reading.PoolUsed == nil) != (reading.PoolTotal == nil) {
			t.Errorf("age %v: got %v %v, want set %v", age, reading.PoolUsed, reading.PoolTotal, wantSet)
		}
	}
}
