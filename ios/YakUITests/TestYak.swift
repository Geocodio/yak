import Foundation
import Network

/// A Yak on this machine for the UI tests: the few API answers the app needs and pages that need a web session.
/// `POST /api/app/v1/desktop-session` hands out a code, `/desktop/session` turns it into a cookie, and every page
/// without that cookie goes to `/login`, as on the real server.
final class TestYak: @unchecked Sendable {
    private let listener: NWListener
    private let queue = DispatchQueue(label: "TestYak")
    /// Used on `queue` only.
    private var session = 0
    private var codes: [String: String] = [:]

    var port: UInt16 { listener.port?.rawValue ?? 0 }
    var address: String { "http://127.0.0.1:\(port)" }

    init() throws {
        listener = try NWListener(using: .tcp, on: .any)
        let ready = DispatchSemaphore(value: 0)
        listener.stateUpdateHandler = { if case .ready = $0 { ready.signal() } }
        listener.newConnectionHandler = { [weak self] connection in
            guard let self else { return }
            connection.start(queue: queue)
            receive(on: connection, buffer: Data())
        }
        listener.start(queue: queue)
        guard ready.wait(timeout: .now() + 10) == .success else { throw NWError.posix(.ETIMEDOUT) }
    }

    func stop() { listener.cancel() }

    /// Ends the web session, so the next page load goes to the login page.
    func endSession() { queue.sync { session += 1 } }

    private func receive(on connection: NWConnection, buffer: Data) {
        connection.receive(minimumIncompleteLength: 1, maximumLength: 65536) { [weak self] data, _, isComplete, error in
            guard let self else { return }
            let buffer = buffer + (data ?? Data())
            if let request = Request(buffer) {
                queue.asyncAfter(deadline: .now() + (request.path == "/slow" ? 3 : 0)) { [self] in
                    connection.send(
                        content: answer(request), completion: .contentProcessed { _ in connection.cancel() })
                }
            } else if isComplete || error != nil {
                connection.cancel()
            } else {
                receive(on: connection, buffer: buffer)
            }
        }
    }

    private struct Request {
        let method: String
        let path: String
        let headers: String
        let body: String

        /// Nil until the whole request arrived.
        init?(_ data: Data) {
            guard let end = data.range(of: Data("\r\n\r\n".utf8)) else { return nil }
            headers = String(decoding: data[..<end.lowerBound], as: UTF8.self)
            let length =
                headers.split(separator: "\r\n").first { $0.lowercased().hasPrefix("content-length:") }
                .flatMap { Int($0.split(separator: ":")[1].trimmingCharacters(in: .whitespaces)) } ?? 0
            guard data.count - end.upperBound >= length else { return nil }
            body = String(decoding: data[end.upperBound...], as: UTF8.self)
            let line = headers.prefix { $0 != "\r\n" }.split(separator: " ")
            guard line.count >= 2 else { return nil }
            method = String(line[0])
            path = String(line[1])
        }
    }

    private func answer(_ request: Request) -> Data {
        switch (request.method, request.path) {
        case ("GET", "/api/app/v1/instance"):
            return json(
                #"{"api":{"current":1,"min":1},"name":"Example Yak","pairing":{"address":true,"qr":true},"yak":true}"#)
        case ("POST", "/api/app/v1/device/pair"):
            return json(
                """
                {"device":{"id":1,"kind":"phone","name":"Test phone"},"token":"paired",
                 "user":{"email":"person@example.test","id":1,"name":"Test Person"}}
                """)
        case ("GET", "/api/app/v1/me"):
            return json(me(name: request.headers.contains("Bearer other") ? "Other Yak" : "Example Yak"))
        case ("POST", "/api/app/v1/desktop-session"):
            let body = try? JSONSerialization.jsonObject(with: Data(request.body.utf8)) as? [String: String]
            let code = "code\(codes.count)"
            codes[code] = body?["path"] ?? "/"
            return json(
                #"{"redeemUrl":"\#(address)/desktop/session","code":"\#(code)","expiresAt":"2099-01-01T00:00:00+00:00"}"#
            )
        case ("POST", "/desktop/session"):
            guard let path = codes.removeValue(forKey: String(request.body.dropFirst("code=".count))) else {
                return response("403 Forbidden", type: "text/html", body: "Refused")
            }
            return redirect(to: path, cookie: "session=\(session)")
        case (_, let path) where path.hasPrefix("/api/"):
            return response(
                "404 Not Found", type: "application/json", body: #"{"error":"not_found","message":"Not found."}"#)
        case (_, "/login"): return page("Login page", "")
        case (_, "/slow"): return redirect(to: "http://localhost:\(port)/outside")
        case (_, "/framed-link") where request.headers.contains("session=\(session)"):
            return page(
                "Page /framed-link",
                """
                <iframe width="300" height="200" sandbox="allow-top-navigation"
                  srcdoc="<a target=_top href='\(address)/slow'>Slow link</a>"></iframe>
                """)
        case (_, "/framed-anchor") where request.headers.contains("session=\(session)"):
            return page(
                "Page /framed-anchor",
                """
                <iframe width="300" height="200" sandbox="allow-scripts allow-top-navigation" srcdoc="
                  <a id=anchor target=_top href='\(address)/framed-anchor#here'>Anchor</a><p id=done></p>
                  <a id=top target=_top href='http://localhost:\(port)/outside'></a>
                  <script>
                    document.getElementById('anchor').onclick = () => setTimeout(() => {
                      document.getElementById('top').click();
                      document.getElementById('done').textContent = 'Clicked by a script';
                    }, 2500);
                  </script>"></iframe>
                """)
        case (_, "/framed") where request.headers.contains("session=\(session)"):
            // A framed page whose script clicks its own link, again and again.
            return page(
                "Page /framed",
                """
                <iframe width="300" height="200" sandbox="allow-scripts allow-popups allow-modals allow-top-navigation" srcdoc="
                  <a id=link target=_blank href='http://localhost:\(port)/outside'>Framed link</a>
                  <a id=top target=_top href='http://localhost:\(port)/outside'>Top</a>
                  <button onclick='alert(1)'>Ask</button><p id=count></p>
                  <script>
                    let count = 0;
                    setInterval(() => {
                      link.click();
                      window.open(link.href);
                      document.getElementById('top').click();
                      if (++count === 3) document.getElementById('count').textContent = 'Clicked by a script';
                    }, 1500);
                  </script>"></iframe>
                """)
        default:
            guard request.headers.contains("session=\(session)") else { return redirect(to: "/login") }
            return page(
                "Page \(request.path)",
                """
                <p><a href="/threads/abc12345">Open the thread</a></p>
                <p><a href="http://branch.localhost:\(port)/preview">Open the preview</a></p>
                <p><a href="http://localhost:\(port)/outside">Open another site</a></p>
                <p><a href="/framed">Open the framed page</a></p>
                <p><a href="/framed-link">Open the framed link</a></p>
                <p><a href="/framed-anchor">Open the framed anchor</a></p>
                <p><button onclick="webkit.messageHandlers.yakApp.postMessage({type: 'openSettings'})">App settings</button></p>
                """)
        }
    }

    private func me(name: String) -> String {
        """
        {"attachments":{"maxFileBytes":10485760,"maxFiles":8},
         "device":{"id":1,"kind":"phone","name":"Test phone","pairedAt":"2026-11-12T10:00:00+00:00"},
         "features":{"liveActivities":false,"widgets":false},
         "instance":{"name":"\(name)","url":"\(address)","version":"2026.11.1"},
         "needsYouCount":0,"previews":{"hostSuffix":"localhost"},
         "push":{"apns":false,"bundleId":null,"environment":null},
         "realtime":{"host":"127.0.0.1","key":"key","port":1,"scheme":"http"},
         "terminal":{"wsUrl":"ws://127.0.0.1:1/terminal"},
         "user":{"email":"person@example.test","id":1,"initials":"TP","isAdmin":false,"name":"Test Person"}}
        """
    }

    private func page(_ title: String, _ body: String) -> Data {
        response(
            "200 OK", type: "text/html",
            body: """
                <!doctype html><title>\(title)</title><meta name="viewport" content="width=device-width">
                <body style="font: 20px sans-serif; padding: 60px 20px"><h1>\(title)</h1>\(body)
                """)
    }

    private func json(_ body: String) -> Data { response("200 OK", type: "application/json", body: body) }

    private func redirect(to path: String, cookie: String? = nil) -> Data {
        let cookie = cookie.map { "Set-Cookie: \($0); Path=/\r\n" } ?? ""
        return response("303 See Other", type: "text/html", body: "", headers: "Location: \(path)\r\n\(cookie)")
    }

    private func response(_ status: String, type: String, body: String, headers: String = "") -> Data {
        Data(
            """
            HTTP/1.1 \(status)\r
            Content-Type: \(type); charset=utf-8\r
            Content-Length: \(body.utf8.count)\r
            Cache-Control: no-store\r
            X-Yak-Protocol: 1\r
            Connection: close\r
            \(headers)\r
            \(body)
            """.utf8)
    }
}
