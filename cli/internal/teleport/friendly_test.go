package teleport

import (
	"fmt"
	"strings"
	"testing"

	"github.com/geocodio/yak/cli/internal/api"
	"github.com/geocodio/yak/cli/internal/session"
)

func TestFriendlyExpiryUsesServerMinutes(t *testing.T) {
	cases := map[string]string{
		"45": "That teleport expired after 45 minutes without activity. Nothing changed. Run yak teleport again.",
		"":   "That teleport expired after a while without activity. Nothing changed. Run yak teleport again.",
	}
	for minutes, want := range cases {
		details := map[string]any{}
		if minutes != "" {
			details["minutes"] = minutes
		}
		got := friendly(&api.Error{Status: 409, Code: "teleport_expired", Details: details})
		if got.Error() != want {
			t.Errorf("minutes=%q: got %q, want %q", minutes, got.Error(), want)
		}
	}
}

func TestLineTooLongDoesNotSuggestARetry(t *testing.T) {
	got := resumable(fmt.Errorf("s.jsonl has a line longer than 16 MiB: %w", session.ErrLineTooLong)).Error()
	if strings.Contains(got, "to resume") || !strings.Contains(got, "will stop at the same line") {
		t.Fatalf("got %q", got)
	}
}
