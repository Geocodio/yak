package main

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"net/http"
	"os"
	"strings"
	"time"
)

// ErrDenied is returned when Yak refuses a terminal token for any reason.
var ErrDenied = errors.New("terminal token denied")

// Grant is what Yak returns for a redeemed terminal token.
type Grant struct {
	ThreadID  int64
	UserID    int64
	Address   string
	Container string
	// User is the person's own shell user in the sandbox.
	User string
	TTL  time.Duration
}

// Redeemer exchanges a one-time terminal token and a public key for a Grant.
type Redeemer interface {
	Redeem(ctx context.Context, token, publicKey, origin string) (Grant, error)
}

// Checker asks Yak whether a granted session may keep running.
type Checker interface {
	// Check returns ErrDenied only when Yak answers 403; any other failure is a different error.
	Check(ctx context.Context, grant Grant) error
}

// YakClient redeems terminal tokens against POST /internal/ssh/terminal/redeem.
type YakClient struct {
	BaseURL   string
	TokenFile string
	HTTP      *http.Client
}

// Redeem never includes the token, the key or the response body in its errors.
func (c *YakClient) Redeem(ctx context.Context, token, publicKey, origin string) (Grant, error) {
	secret, err := os.ReadFile(c.TokenFile)
	if err != nil {
		return Grant{}, errors.New("yak token file unreadable")
	}

	payload, _ := json.Marshal(map[string]string{"token": token, "public_key": publicKey, "origin": origin})

	ctx, cancel := context.WithTimeout(ctx, 5*time.Second)
	defer cancel()

	request, err := http.NewRequestWithContext(ctx, http.MethodPost,
		strings.TrimRight(c.BaseURL, "/")+"/internal/ssh/terminal/redeem", bytes.NewReader(payload))
	if err != nil {
		return Grant{}, errors.New("yak redeem request invalid")
	}
	request.Header.Set("Authorization", "Bearer "+strings.TrimSpace(string(secret)))
	request.Header.Set("Content-Type", "application/json")
	request.Header.Set("Accept", "application/json")

	client := c.HTTP
	if client == nil {
		client = http.DefaultClient
	}

	response, err := client.Do(request)
	if err != nil {
		return Grant{}, errors.New("yak redeem request failed")
	}
	defer response.Body.Close()

	if response.StatusCode != http.StatusOK {
		return Grant{}, ErrDenied
	}

	var reply struct {
		ThreadID  int64  `json:"thread_id"`
		UserID    int64  `json:"user_id"`
		Address   string `json:"address"`
		Container string `json:"container"`
		User      string `json:"user"`
		TTL       int    `json:"ttl"`
	}
	if err := json.NewDecoder(response.Body).Decode(&reply); err != nil || reply.Address == "" {
		return Grant{}, ErrDenied
	}

	return Grant{
		ThreadID:  reply.ThreadID,
		UserID:    reply.UserID,
		Address:   reply.Address,
		Container: reply.Container,
		User:      shellUser(reply.User),
		TTL:       time.Duration(reply.TTL) * time.Second,
	}, nil
}

// shellUser keeps only a name a person's sandbox user can have (a lower-case letter, then up to 31 lower-case letters,
// digits, dashes or underscores), so the ssh argument never carries anything else. A Yak that sends none, or one that
// names root or the agent, gets the old shared user, which the sandbox refuses with a message.
func shellUser(name string) string {
	if len(name) == 0 || len(name) > 32 || name[0] < 'a' || name[0] > 'z' || name == "root" || name == "yak" {
		return "dev"
	}
	for _, r := range name {
		if !(r >= 'a' && r <= 'z' || r >= '0' && r <= '9' || r == '-' || r == '_') {
			return "dev"
		}
	}
	return name
}

// Check posts to /internal/ssh/terminal/check. Only a 403 is ErrDenied, so an outage keeps sessions alive.
func (c *YakClient) Check(ctx context.Context, grant Grant) error {
	secret, err := os.ReadFile(c.TokenFile)
	if err != nil {
		return errors.New("yak token file unreadable")
	}

	payload, _ := json.Marshal(map[string]int64{"thread_id": grant.ThreadID, "user_id": grant.UserID})

	ctx, cancel := context.WithTimeout(ctx, 5*time.Second)
	defer cancel()

	request, err := http.NewRequestWithContext(ctx, http.MethodPost,
		strings.TrimRight(c.BaseURL, "/")+"/internal/ssh/terminal/check", bytes.NewReader(payload))
	if err != nil {
		return errors.New("yak check request invalid")
	}
	request.Header.Set("Authorization", "Bearer "+strings.TrimSpace(string(secret)))
	request.Header.Set("Content-Type", "application/json")
	request.Header.Set("Accept", "application/json")

	client := c.HTTP
	if client == nil {
		client = http.DefaultClient
	}

	response, err := client.Do(request)
	if err != nil {
		return errors.New("yak check request failed")
	}
	defer response.Body.Close()

	switch response.StatusCode {
	case http.StatusOK:
		return nil
	case http.StatusForbidden:
		return ErrDenied
	default:
		return errors.New("yak check unexpected status")
	}
}
