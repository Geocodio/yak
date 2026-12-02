import Foundation

/// The Deployments and PR reviews pages of the embedded app, as the stub serves them: a fixture page that speaks the
/// script bridge's page form of `ready` and carries one link of each kind (a thread, a page of the same area, a page
/// of the other area, and an outside address).
extension StubEmbed {
    /// How long `pages-slow` holds a page load before the stub gives up waiting for the release.
    static let slowPageLimit = Duration.seconds(120)

    private static let adminPagePatterns = [
        #"^/app/embed/deployments$"#, #"^/app/embed/deployments/[A-Za-z0-9]{8}$"#, #"^/app/embed/pr-reviews$"#,
        #"^/app/embed/pr-reviews/[A-Za-z0-9._-]{1,100}(/[A-Za-z0-9._-]{1,100})?/[0-9]{1,10}$"#,
    ]

    static func isAdminPage(_ path: String) -> Bool {
        !path.split(separator: "/").contains(where: { $0 == "." || $0 == ".." })
            && adminPagePatterns.contains { path.range(of: $0, options: .regularExpression) != nil }
    }

    func adminPage(_ request: StubRequest, context: StubContext) -> StubReply {
        let isAllowed = lock.withLock { () -> Bool in
            pageLoads += 1
            if context.scenario == "pages-signed-out" { return false }
            if expiresNextLoad {
                expiresNextLoad = false
                return false
            }
            return Self.sessionToken(in: request).map(sessions.contains) ?? false
        }
        guard isAllowed else {
            return StubReply(
                answer: .reply(status: 401, contentType: "text/html", body: Data("<p>Unauthenticated.</p>".utf8)),
                headers: ["Cache-Control": "no-store"])
        }
        switch context.scenario {
        case "pages-failed":
            return StubReply(answer: .reply(status: 500, contentType: "text/plain", body: Data("Server error".utf8)))
        case "pages-refused":
            return StubReply(answer: .reply(status: 403, contentType: "text/plain", body: Data("Forbidden".utf8)))
        default: break
        }
        var reply = StubReply(
            answer: .reply(
                status: 200, contentType: "text/html; charset=utf-8",
                body: Data(Self.adminHTML(path: request.path).utf8)),
            headers: ["Cache-Control": "no-store"])
        if context.scenario == "pages-slow" {
            reply.hold = { [self] in
                let deadline = ContinuousClock.now + Self.slowPageLimit
                while !lock.withLock({ isReleased }), ContinuousClock.now < deadline {
                    try? await Task.sleep(for: .milliseconds(50))
                }
            }
        }
        return reply
    }

    /// What the page calls itself, as the web pages' document titles do.
    static func adminTitle(path: String) -> String {
        switch path {
        case "/app/embed/deployments": "Deployments"
        case "/app/embed/pr-reviews": "PR reviews"
        default: path.hasPrefix("/app/embed/deployments/") ? "retry-failed-rows.yak.example.com" : "example/web #2301"
        }
    }

    /// `path` passed `isAdminPage`, so it is safe inside a script string.
    static func adminHTML(path: String) -> String {
        let title = adminTitle(path: path)
        return #"""
            <!doctype html>
            <html lang="en">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>\#(title)</title>
            <style>
            :root { color-scheme: light dark; --page: #ffffff; --text: #1b1b1f; --muted: #4a4a52; --fill: #e9e9ee; --line: #6b6b75; }
            @media (prefers-color-scheme: dark) { :root { --page: #1c1c1e; --text: #f4f4f6; --muted: #c4c4cc; --fill: #38383d; --line: #a0a0aa; } }
            body { font: 1.0625rem -apple-system, sans-serif; margin: 1rem; line-height: 1.4; background: var(--page); color: var(--text); }
            h1 { font-size: 1.5rem; margin: 0 0 0.5rem; }
            p { color: var(--muted); margin: 0.25rem 0; }
            ul { list-style: none; padding: 0; }
            li { margin-bottom: 0.5rem; }
            a, button { display: block; font: inherit; color: var(--text); background: var(--fill); border: 1px solid var(--line); border-radius: 0.5rem; line-height: 2.75rem; min-height: 2.75rem; padding: 0 1rem; text-decoration: none; text-align: left; width: 100%; box-sizing: border-box; }
            </style>
            </head>
            <body>
            <main>
            <h1 data-testid="page-title">\#(title)</h1>
            <p data-testid="page-path">\#(path)</p>
            <ul>
            <li><a href="/app/embed/deployments/a1B2c3D4" data-testid="link-deployment">Open the deployment retry-failed-rows</a></li>
            <li><a href="/app/embed/pr-reviews/example/web/2301" data-testid="link-review">Open the review of example/web #2301</a></li>
            <li><a href="/threads/d0e515ef" data-testid="link-thread">Open the thread of this deployment</a></li>
            <li><button id="outside" data-testid="link-outside">Open the documentation</button></li>
            <li><button id="expire" data-testid="page-expire">Expire the session</button></li>
            </ul>
            </main>
            <script>
            (function () {
              function post(message) {
                message.v = 1;
                var handlers = window.webkit && window.webkit.messageHandlers;
                if (handlers && handlers.yak) { handlers.yak.postMessage(message); }
              }
              document.getElementById("outside").addEventListener("click", function () {
                post({ type: "link", url: "https://example.com/docs" });
              });
              document.getElementById("expire").addEventListener("click", function () {
                post({ type: "auth", state: "expired" });
              });
              post({ type: "ready", url: location.pathname + location.search, title: "\#(title)" });
            })();
            </script>
            </body>
            </html>
            """#
    }
}
