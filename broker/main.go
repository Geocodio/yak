package main

import (
	"context"
	"log/slog"
	"os"
	"os/signal"
	"strings"
	"syscall"
)

func main() {
	logger := slog.New(slog.NewJSONHandler(os.Stderr, nil))
	slog.SetDefault(logger)
	address := os.Getenv("YAK_BROKER_REDIS_ADDR")
	if address == "" {
		address = "127.0.0.1:6379"
	}
	server, err := serverName(os.Getenv("YAK_BROKER_SERVER"))
	if err != nil {
		logger.Error("server name not valid", "error", err)
		os.Exit(1)
	}
	client := newRedisClient(address, os.Getenv("YAK_BROKER_REDIS_USER"), os.Getenv("YAK_BROKER_REDIS_PASSWORD"))

	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGTERM, syscall.SIGINT)
	defer stop()
	handle, err := runProxy(ctx, server, logger)
	if err != nil {
		logger.Error("auth proxy not started", "error", err)
		os.Exit(1)
	}
	checker := NewFileExposureChecker(strings.Split(os.Getenv("YAK_BROKER_SHARED_CLAUDE_REFRESH_SHA256"), ","))
	if err := New(client, IncusSpawner{}, handle.Revoker, logger, WithExposureChecker(checker), WithServer(server)).Run(ctx); err != nil {
		logger.Error("broker stopped", "error", err)
		os.Exit(1)
	}
}
