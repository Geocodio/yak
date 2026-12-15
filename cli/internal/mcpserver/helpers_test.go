package mcpserver

import (
	"io"
	"net/http"
	"strings"
)

type roundTrip func(*http.Request) (*http.Response, error)

func (f roundTrip) RoundTrip(r *http.Request) (*http.Response, error) { return f(r) }

func bodyOf(s string) io.ReadCloser { return io.NopCloser(strings.NewReader(s)) }
