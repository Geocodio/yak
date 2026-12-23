package main

import "github.com/redis/go-redis/v9"

// newRedisClient honors a context deadline on a call already in flight, which
// the append retries rely on to bound a hanging Redis.
func newRedisClient(address, user, password string) *redis.Client {
	return redis.NewClient(&redis.Options{Addr: address, Username: user, Password: password, ContextTimeoutEnabled: true})
}
