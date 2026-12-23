package main

import (
	"bufio"
	"context"
	"encoding/json"
	"errors"
	"os"
	"os/exec"
	"strconv"
	"strings"
	"sync"
	"time"
)

const (
	hostKey = "broker:host"
	// poolStaleAfter is how long the last good pool reading stands in for failed reads.
	poolStaleAfter = 5 * time.Minute
	hostWriteLimit = 5 * time.Second
	hostWarnEvery  = 30 * time.Second
	incusWaitDelay = time.Second
)

// hostReading is the JSON the app reads from broker:host. The pool fields are null while unknown.
type hostReading struct {
	At              int64   `json:"at"`
	MemoryTotal     int64   `json:"memory_total"`
	MemoryAvailable int64   `json:"memory_available"`
	Load1           float64 `json:"load1"`
	CPUThreads      int     `json:"cpu_threads"`
	PoolUsed        *int64  `json:"pool_used"`
	PoolTotal       *int64  `json:"pool_total"`
}

// hostFiles reads the machine's /proc files below root, which is empty in production.
type hostFiles struct{ root string }

// read returns the reading without the pool. Any missing or odd file is an error: a half-true reading is worse than none.
func (f hostFiles) read(now time.Time) (hostReading, error) {
	reading := hostReading{At: now.Unix()}
	meminfo, err := os.ReadFile(f.root + "/proc/meminfo")
	if err != nil {
		return reading, err
	}
	total, okTotal := kibibytesOf(string(meminfo), "MemTotal:")
	available, okAvailable := kibibytesOf(string(meminfo), "MemAvailable:")
	if !okTotal || !okAvailable {
		return reading, errors.New("meminfo has no MemTotal or MemAvailable")
	}
	reading.MemoryTotal, reading.MemoryAvailable = total, available

	// A missing arcstats is normal: the machine has no ZFS.
	if arc, err := os.ReadFile(f.root + "/proc/spl/kstat/zfs/arcstats"); err == nil {
		size, okSize := arcValue(string(arc), "size")
		minimum, okMinimum := arcValue(string(arc), "c_min")
		if okSize && okMinimum {
			reading.MemoryAvailable += max(0, size-minimum)
		}
	}

	loadavg, err := os.ReadFile(f.root + "/proc/loadavg")
	if err != nil {
		return reading, err
	}
	fields := strings.Fields(string(loadavg))
	if len(fields) == 0 {
		return reading, errors.New("loadavg is empty")
	}
	if reading.Load1, err = strconv.ParseFloat(fields[0], 64); err != nil {
		return reading, err
	}

	cpuinfo, err := os.ReadFile(f.root + "/proc/cpuinfo")
	if err != nil {
		return reading, err
	}
	for _, line := range strings.Split(string(cpuinfo), "\n") {
		if name, _, found := strings.Cut(line, ":"); found && strings.TrimSpace(name) == "processor" {
			reading.CPUThreads++
		}
	}
	if reading.CPUThreads == 0 {
		return reading, errors.New("cpuinfo lists no processor")
	}
	return reading, nil
}

// kibibytesOf returns the bytes of a "Name:   123 kB" line in meminfo.
func kibibytesOf(meminfo, name string) (int64, bool) {
	for _, line := range strings.Split(meminfo, "\n") {
		fields := strings.Fields(line)
		if len(fields) >= 3 && fields[0] == name && fields[2] == "kB" {
			value, err := strconv.ParseInt(fields[1], 10, 64)
			return value * 1024, err == nil
		}
	}
	return 0, false
}

// arcValue returns the value of a "name type data" line in arcstats.
func arcValue(arcstats, name string) (int64, bool) {
	scanner := bufio.NewScanner(strings.NewReader(arcstats))
	for scanner.Scan() {
		fields := strings.Fields(scanner.Text())
		if len(fields) == 3 && fields[0] == name {
			value, err := strconv.ParseInt(fields[2], 10, 64)
			return value, err == nil
		}
	}
	return 0, false
}

// incusPool reads the default storage pool's space with the incus command.
// The command is killed when the context ends, and WaitDelay frees the caller if it ignores that.
func incusPool(ctx context.Context) (used, total int64, err error) {
	command := exec.CommandContext(ctx, "incus", "query", "/1.0/storage-pools/default/resources")
	command.WaitDelay = incusWaitDelay
	output, err := command.Output()
	if err != nil {
		return 0, 0, err
	}
	var resources struct {
		Space struct {
			Used  int64 `json:"used"`
			Total int64 `json:"total"`
		} `json:"space"`
	}
	if err := json.Unmarshal(output, &resources); err != nil {
		return 0, 0, err
	}
	if resources.Space.Total <= 0 {
		return 0, 0, errors.New("pool reports no space")
	}
	return resources.Space.Used, resources.Space.Total, nil
}

// poolMemory keeps the last good pool reading between reads.
type poolMemory struct {
	mu        sync.Mutex
	used      int64
	total     int64
	known     bool
	goodSince time.Time
}

func (p *poolMemory) store(used, total int64, now time.Time) {
	p.mu.Lock()
	defer p.mu.Unlock()
	p.used, p.total, p.known, p.goodSince = used, total, true, now
}

func (p *poolMemory) fill(reading *hostReading, now time.Time) {
	p.mu.Lock()
	defer p.mu.Unlock()
	if p.known && now.Sub(p.goodSince) <= poolStaleAfter {
		used, total := p.used, p.total
		reading.PoolUsed, reading.PoolTotal = &used, &total
	}
}

// warnHost logs a host reading problem at most once every hostWarnEvery.
func (b *Broker) warnHost(message string, err error) {
	b.hostWarnMu.Lock()
	due := time.Since(b.hostWarnedAt) >= hostWarnEvery
	if due {
		b.hostWarnedAt = time.Now()
	}
	b.hostWarnMu.Unlock()
	if due {
		b.logger.Warn(message, "error", err)
	}
}

// publishHostReadings writes broker:host until the context ends. The pool is read in its own
// goroutine, so a hanging incus command never stops the readings.
func (b *Broker) publishHostReadings(ctx context.Context, files hostFiles, pool func(context.Context) (used, total int64, err error)) {
	var memory poolMemory
	b.wg.Add(1)
	go func() {
		defer b.wg.Done()
		b.every(ctx, b.poolEvery, func() {
			poolCtx, cancel := context.WithTimeout(ctx, b.poolLimit)
			defer cancel()
			used, total, err := pool(poolCtx)
			if err != nil {
				if ctx.Err() == nil {
					b.warnHost("pool reading failed", err)
				}
				return
			}
			memory.store(used, total, time.Now())
		})
	}()
	b.every(ctx, b.hostEvery, func() {
		now := time.Now()
		reading, err := files.read(now)
		if err != nil {
			b.warnHost("host reading failed", err)
			return
		}
		memory.fill(&reading, now)
		encoded, _ := json.Marshal(reading)
		writeCtx, cancel := context.WithTimeout(ctx, hostWriteLimit)
		defer cancel()
		if err := b.redis.Set(writeCtx, b.key(hostKey), encoded, b.hostExpiry).Err(); err != nil && ctx.Err() == nil {
			b.warnHost("write host reading failed", err)
		}
	})
}

// every runs work now and then at each interval until the context ends.
func (b *Broker) every(ctx context.Context, interval time.Duration, work func()) {
	ticker := time.NewTicker(interval)
	defer ticker.Stop()
	for {
		work()
		select {
		case <-ctx.Done():
			return
		case <-ticker.C:
		}
	}
}
