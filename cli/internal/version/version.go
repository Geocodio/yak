// Package version holds the build version and the wire protocol number.
package version

import "fmt"

// Version is overridden at release time with -ldflags -X.
var Version = "0.2.6"

// ProtocolVersion is sent as X-Yak-Protocol on every request. The changes per number are in docs/api-changelog.md.
const ProtocolVersion = 2

// UserAgent returns the contract User-Agent; amd64 is reported as x86_64.
func UserAgent(goos, goarch string) string {
	if goarch == "amd64" {
		goarch = "x86_64"
	}
	return fmt.Sprintf("yak-cli/%s (%s; %s)", Version, goos, goarch)
}
