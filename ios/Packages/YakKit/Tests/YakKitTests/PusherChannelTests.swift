import Foundation
import Testing

@testable import YakKit

private actor AuthCallRecorder {
    private(set) var values: [AuthCall] = []
    func append(_ socketID: String, _ channel: String) { values.append(AuthCall(socketID: socketID, channel: channel)) }
}

private struct AuthCall: Equatable, Sendable {
    let socketID: String
    let channel: String
}

private let threadID = "d0e515ef"
private let otherThreadID = "aa11bb22"

private func makeRealtime(
    server: FakeWebSocketServer, clock: ManualClock, authorizer: @escaping ChannelAuthorizer
) -> RealtimeClient {
    RealtimeClient(
        configuration: RealtimeConfiguration(
            Me.Realtime(host: "ws.example.test", key: "reverb-key", port: 443, scheme: "https"),
            appVersion: "1.0.0"),
        connector: server, authorizer: authorizer, clock: clock)
}

private func recordingAuthorizer(_ calls: AuthCallRecorder) -> ChannelAuthorizer {
    { socket, channel throws(APIFailure) in
        await calls.append(socket, channel)
        return ChannelAuthorization(
            auth: "reverb-key:\(socket)", channelData: channel.hasPrefix("presence-") ? #"{"user_id":7}"# : nil)
    }
}

private func confirmBoth(_ connection: FakeConnection, thread: String = threadID) async {
    await connection.serverSends(Frames.subscribed("private-thread.\(thread)"))
    await connection.serverSends(Frames.subscribed("presence-thread-presence.\(thread)"))
}

private func eventJSON(sequence: Int) throws -> String {
    let scenario = try JSONSerialization.jsonObject(with: Scenarios.data("events/simple-turn")) as? [String: Any]
    let broadcasts = try #require(scenario?["broadcasts"] as? [[String: Any]])
    let event = try #require(broadcasts.first { ($0["sequence"] as? Int) == sequence })
    return String(decoding: try JSONSerialization.data(withJSONObject: event), as: UTF8.self)
}

private let desktopChannel = "private-desktop.12"

private func desktopFrame(_ event: String, _ data: String) -> String {
    let escaped = data.replacingOccurrences(of: "\\", with: "\\\\").replacingOccurrences(of: "\"", with: "\\\"")
    return #"{"event":"\#(event)","channel":"\#(desktopChannel)","data":"\#(escaped)"}"#
}

@Suite struct PersonChannelTests {
    @Test func subscribesWithTheSignedFrameAndDecodesBothEvents() async throws {
        let server = FakeWebSocketServer()
        let calls = AuthCallRecorder()
        let realtime = makeRealtime(server: server, clock: ManualClock(), authorizer: recordingAuthorizer(calls))
        let messages = StreamRecorder(await realtime.subscribe(personChannel: desktopChannel))
        await realtime.start()
        let connection = await server.waitForConnection(0)
        await connection.serverSends(Frames.established(socketID: "1.1", activityTimeout: 30))
        await connection.waitForSent(1)
        #expect(await calls.values == [AuthCall(socketID: "1.1", channel: desktopChannel)])
        let sentText = try #require(await connection.sent.first)
        let sent = try #require(PusherFrame.decode(sentText))
        #expect(sent.event == "pusher:subscribe")
        #expect(sent.data?.contains(#""channel":"\#(desktopChannel)""#) == true)
        #expect(sent.data?.contains(#""auth":"reverb-key:1.1""#) == true)
        await connection.serverSends(Frames.subscribed(desktopChannel))
        _ = try await messages.next { $0 == .subscribed }
        let payload = String(decoding: try Fixtures.data("desktop-notification"), as: UTF8.self)
        await connection.serverSends(desktopFrame("desktop.notification", payload))
        await connection.serverSends(desktopFrame("needs-you.changed", "{}"))
        let notification = try await messages.next {
            if case .notification = $0 { return true } else { return false }
        }
        guard case .notification(let value) = notification else { return }
        #expect(value.title == "Plain team thread" && value.kind == "thread" && value.needsYouCount == 0)
        _ = try await messages.next { $0 == .needsYouChanged }
        await realtime.stop()
    }

    @Test func aReconnectSubscribesAgainAndAnnouncesLiveThenSubscribed() async throws {
        let server = FakeWebSocketServer()
        let clock = ManualClock()
        let calls = AuthCallRecorder()
        let realtime = makeRealtime(server: server, clock: clock, authorizer: recordingAuthorizer(calls))
        let messages = StreamRecorder(await realtime.subscribe(personChannel: desktopChannel))
        await realtime.start()
        let first = await server.waitForConnection(0)
        await first.serverSends(Frames.established(socketID: "1.1", activityTimeout: 30))
        await first.waitForSent(1)
        await first.serverSends(Frames.subscribed(desktopChannel))
        _ = try await messages.next { $0 == .subscribed }
        await first.drop()
        await clock.waitForSleeper(endingAt: .seconds(1))
        await clock.advance(by: .seconds(1))
        let second = await server.waitForConnection(1)
        await second.serverSends(Frames.established(socketID: "2.2", activityTimeout: 30))
        await second.waitForSent(1)
        await second.serverSends(Frames.subscribed(desktopChannel))
        _ = try await messages.next { $0 == .connection(.live) }
        _ = try await messages.next { $0 == .subscribed }
        #expect(await messages.values.filter { $0 == .subscribed }.count == 2)
        #expect(await calls.values.last == AuthCall(socketID: "2.2", channel: desktopChannel))
        await realtime.stop()
    }

    @Test func anAuthorizationFailureYieldsSubscriptionFailed() async throws {
        let server = FakeWebSocketServer()
        let failure = APIFailure.server(APIError(status: 403, code: "forbidden", message: "No.", details: [:]))
        let realtime = makeRealtime(
            server: server, clock: ManualClock(), authorizer: { _, _ throws(APIFailure) in throw failure })
        let messages = StreamRecorder(await realtime.subscribe(personChannel: desktopChannel))
        await realtime.start()
        let connection = await server.waitForConnection(0)
        await connection.serverSends(Frames.established(socketID: "1.1", activityTimeout: 30))
        _ = try await messages.next { $0 == .subscriptionFailed(failure) }
        await realtime.stop()
    }

    @Test func anUnknownEventIsIgnoredAndSuspendLeavesTheChannel() async throws {
        let server = FakeWebSocketServer()
        let realtime = makeRealtime(
            server: server, clock: ManualClock(), authorizer: recordingAuthorizer(AuthCallRecorder()))
        let messages = StreamRecorder(await realtime.subscribe(personChannel: desktopChannel))
        await realtime.start()
        let connection = await server.waitForConnection(0)
        await connection.serverSends(Frames.established(socketID: "1.1", activityTimeout: 30))
        await connection.waitForSent(1)
        await connection.serverSends(desktopFrame("desktop.something-new", "{}"))
        await connection.serverSends(Frames.subscribed(desktopChannel))
        _ = try await messages.next { $0 == .subscribed }
        #expect(
            await messages.values == [
                .connection(.offline), .connection(.reconnecting), .connection(.live), .subscribed,
            ])
        await realtime.suspend()
        let leaveText = try #require(await connection.sent.last)
        let leave = try #require(PusherFrame.decode(leaveText))
        #expect(leave.event == "pusher:unsubscribe" && leave.data?.contains(desktopChannel) == true)
        await realtime.stop()
    }
}

private actor FailureScript {
    private var failures: [APIFailure]
    private(set) var calls: [String] = []
    init(_ failures: [APIFailure]) { self.failures = failures }
    func next(_ channel: String) -> APIFailure? {
        calls.append(channel)
        return channel == desktopChannel && !failures.isEmpty ? failures.removeFirst() : nil
    }
}

private func failingAuthorizer(_ script: FailureScript) -> ChannelAuthorizer {
    { socket, channel throws(APIFailure) in
        if let failure = await script.next(channel) { throw failure }
        return ChannelAuthorization(auth: "reverb-key:\(socket)", channelData: nil)
    }
}

private func serverFailure(_ status: Int) -> APIFailure {
    .server(APIError(status: status, code: "failed", message: "No.", details: [:]))
}

@Suite struct PersonChannelRecoveryTests {
    @Test func aServerErrorIsRetriedOnTheClockUntilItWorks() async throws {
        let server = FakeWebSocketServer()
        let clock = ManualClock()
        let script = FailureScript([serverFailure(503), serverFailure(503)])
        let realtime = makeRealtime(server: server, clock: clock, authorizer: failingAuthorizer(script))
        let messages = StreamRecorder(await realtime.subscribe(personChannel: desktopChannel))
        await realtime.start()
        let connection = await server.waitForConnection(0)
        await connection.serverSends(Frames.established(socketID: "1.1", activityTimeout: 30))
        _ = try await messages.next { $0 == .subscriptionFailed(serverFailure(503)) }
        await clock.waitForSleeper(endingAt: .seconds(2))
        await clock.advance(by: .seconds(2))
        await clock.waitForSleeper(endingAt: .seconds(12))
        await clock.advance(by: .seconds(10))
        await connection.waitForSent(1)
        #expect(await script.calls.count == 3)
        await connection.serverSends(Frames.subscribed(desktopChannel))
        _ = try await messages.next { $0 == .subscribed }
        await realtime.stop()
    }

    @Test func aRefusalIsNotRetriedAndLeavesAThreadChannelWorking() async throws {
        let server = FakeWebSocketServer()
        let script = FailureScript([serverFailure(403)])
        let realtime = makeRealtime(server: server, clock: ManualClock(), authorizer: failingAuthorizer(script))
        let person = StreamRecorder(await realtime.subscribe(personChannel: desktopChannel))
        let thread = StreamRecorder(await realtime.subscribe(thread: threadID))
        await realtime.start()
        let connection = await server.waitForConnection(0)
        await connection.serverSends(Frames.established(socketID: "1.1", activityTimeout: 30))
        _ = try await person.next { $0 == .subscriptionFailed(serverFailure(403)) }
        await connection.waitForSent(2)
        await confirmBoth(connection)
        _ = try await thread.next { $0 == .subscribed }
        #expect(await script.calls.filter { $0 == desktopChannel }.count == 1)
        await realtime.stop()
    }

    @Test func aRefusingSubscriptionErrorIsNotRetried() async throws {
        let server = FakeWebSocketServer()
        let clock = ManualClock()
        let calls = AuthCallRecorder()
        let realtime = makeRealtime(server: server, clock: clock, authorizer: recordingAuthorizer(calls))
        let messages = StreamRecorder(await realtime.subscribe(personChannel: desktopChannel))
        await realtime.start()
        let connection = await server.waitForConnection(0)
        await connection.serverSends(Frames.established(socketID: "1.1", activityTimeout: 30))
        await connection.waitForSent(1)
        await connection.serverSends(
            #"{"event":"pusher:subscription_error","channel":"\#(desktopChannel)","data":"{\"type\":\"AuthError\",\"status\":403}"}"#
        )
        _ = try await messages.next { $0 == .subscriptionFailed(nil) }
        await clock.advance(by: .seconds(5))
        // The answer to a later ping proves the loop ran past any retry that was due.
        await connection.serverSends(Frames.ping)
        await connection.waitForSent(2)
        #expect(await connection.sent.compactMap(PusherFrame.decode).contains { $0.event == "pusher:pong" })
        #expect(await calls.values.count == 1)
        await realtime.stop()
    }

    @Test func aDifferentNameLeavesTheOldChannel() async throws {
        let server = FakeWebSocketServer()
        let realtime = makeRealtime(
            server: server, clock: ManualClock(), authorizer: recordingAuthorizer(AuthCallRecorder()))
        let first = await realtime.subscribe(personChannel: desktopChannel)
        await realtime.start()
        let connection = await server.waitForConnection(0)
        await connection.serverSends(Frames.established(socketID: "1.1", activityTimeout: 30))
        await connection.waitForSent(1)
        let second = await realtime.subscribe(personChannel: "private-desktop.99")
        withExtendedLifetime((first, second)) {}
        await connection.waitForSent(3)
        let frames = await connection.sent.compactMap(PusherFrame.decode)
        #expect(frames.filter { $0.event == "pusher:unsubscribe" }.count == 1)
        #expect(frames.filter { $0.event == "pusher:unsubscribe" }.first?.data?.contains(desktopChannel) == true)
        withExtendedLifetime((first, second)) {}
        await realtime.stop()
    }

    @Test func aSubscriptionErrorFromTheServerIsRetried() async throws {
        let server = FakeWebSocketServer()
        let clock = ManualClock()
        let realtime = makeRealtime(
            server: server, clock: clock, authorizer: recordingAuthorizer(AuthCallRecorder()))
        let messages = StreamRecorder(await realtime.subscribe(personChannel: desktopChannel))
        await realtime.start()
        let connection = await server.waitForConnection(0)
        await connection.serverSends(Frames.established(socketID: "1.1", activityTimeout: 30))
        await connection.waitForSent(1)
        await connection.serverSends(
            #"{"event":"pusher:subscription_error","channel":"\#(desktopChannel)","data":"{}"}"#)
        _ = try await messages.next { $0 == .subscriptionFailed(nil) }
        await clock.waitForSleeper(endingAt: .seconds(2))
        await clock.advance(by: .seconds(2))
        await connection.waitForSent(2)
        await realtime.stop()
    }
}

@Suite struct PusherChannelTests {
    @Test func aReconnectAuthorizesAgainWithTheNewSocketID() async throws {
        let server = FakeWebSocketServer()
        let clock = ManualClock()
        let calls = AuthCallRecorder()
        let realtime = makeRealtime(server: server, clock: clock, authorizer: recordingAuthorizer(calls))
        let messages = StreamRecorder(await realtime.subscribe(thread: threadID))
        await realtime.start()
        let first = await server.waitForConnection(0)
        await first.serverSends(Frames.established(socketID: "1.1", activityTimeout: 30))
        await first.waitForSent(2)
        await confirmBoth(first)
        _ = try await messages.next { $0 == .subscribed }
        await first.drop()
        await clock.waitForSleeper(endingAt: .seconds(1))
        await clock.advance(by: .seconds(1))
        let second = await server.waitForConnection(1)
        await second.serverSends(Frames.established(socketID: "2.2", activityTimeout: 30))
        await second.waitForSent(2)
        #expect(
            await calls.values == [
                AuthCall(socketID: "1.1", channel: "private-thread.\(threadID)"),
                AuthCall(socketID: "1.1", channel: "presence-thread-presence.\(threadID)"),
                AuthCall(socketID: "2.2", channel: "private-thread.\(threadID)"),
                AuthCall(socketID: "2.2", channel: "presence-thread-presence.\(threadID)"),
            ])
        #expect(await second.sent.allSatisfy { !$0.contains("reverb-key:1.1") })
        await confirmBoth(second)
        _ = try await messages.next { $0 == .subscribed }
        #expect(await messages.values.filter { $0 == .subscribed }.count == 2)
        await realtime.stop()
    }

    @Test func sendsThePresenceChannelData() async throws {
        let server = FakeWebSocketServer()
        let realtime = makeRealtime(
            server: server, clock: ManualClock(), authorizer: recordingAuthorizer(AuthCallRecorder()))
        _ = await realtime.subscribe(thread: threadID)
        await realtime.start()
        let connection = await server.waitForConnection(0)
        await connection.serverSends(Frames.established(socketID: "1.1", activityTimeout: 30))
        await connection.waitForSent(2)
        let sent = await connection.sent
        #expect(
            sent[0]
                == #"{"event":"pusher:subscribe","data":{"auth":"reverb-key:1.1","channel":"private-thread.\#(threadID)"}}"#
        )
        let presence = try #require(
            sent[1].data(using: .utf8).flatMap { try? JSONSerialization.jsonObject(with: $0) }
                as? [String: Any])
        let data = try #require(presence["data"] as? [String: String])
        #expect(data["channel_data"] == #"{"user_id":7}"#)
        #expect(data["channel"] == "presence-thread-presence.\(threadID)")
        await realtime.stop()
    }

    @Test func deliversEventsAndPointers() async throws {
        let server = FakeWebSocketServer()
        let realtime = makeRealtime(
            server: server, clock: ManualClock(), authorizer: recordingAuthorizer(AuthCallRecorder()))
        let messages = StreamRecorder(await realtime.subscribe(thread: threadID))
        await realtime.start()
        let connection = await server.waitForConnection(0)
        await connection.serverSends(Frames.established(socketID: "1.1", activityTimeout: 30))
        await connection.waitForSent(2)
        await connection.serverSends(
            Frames.threadEvent(channel: "private-thread.\(otherThreadID)", data: try eventJSON(sequence: 8)))
        await connection.serverSends(Frames.threadEvent(channel: "private-thread.\(threadID)", data: "not json"))
        await connection.serverSends(
            Frames.threadEvent(channel: "private-thread.\(threadID)", data: try eventJSON(sequence: 8)))
        await connection.serverSends(
            Frames.threadEvent(channel: "private-thread.\(threadID)", data: #"{"sequence":9,"pointer":true}"#))
        let event = try await messages.next {
            if case .event = $0 { return true } else { return false }
        }
        guard case .event(let delivered) = event else { return }
        #expect(delivered.sequence == 8)
        _ = try await messages.next { $0 == .pointer(sequence: 9) }
        #expect(await messages.values.filter { if case .event = $0 { true } else { false } }.count == 1)
        await realtime.stop()
    }

    @Test func aRefusedAuthorizationFailsOnlyThatThread() async throws {
        let server = FakeWebSocketServer()
        let forbidden = APIFailure.server(
            APIError(status: 403, code: "forbidden", message: "Test refusal", details: [:]))
        let realtime = makeRealtime(
            server: server, clock: ManualClock(),
            authorizer: { _, channel throws(APIFailure) in
                if channel.hasSuffix(otherThreadID) { throw forbidden }
                return ChannelAuthorization(auth: "k:1", channelData: nil)
            })
        let refused = StreamRecorder(await realtime.subscribe(thread: otherThreadID))
        let allowed = StreamRecorder(await realtime.subscribe(thread: threadID))
        await realtime.start()
        let connection = await server.waitForConnection(0)
        await connection.serverSends(Frames.established(socketID: "1.1", activityTimeout: 30))
        _ = try await refused.next { $0 == .subscriptionFailed(forbidden) }
        await connection.waitForSent(2)
        await confirmBoth(connection)
        _ = try await allowed.next { $0 == .subscribed }
        #expect(await refused.values.contains(.subscribed) == false)
        await realtime.stop()
    }

    @Test func unauthorizedIsPassedOn() async throws {
        let server = FakeWebSocketServer()
        let revoked = APIFailure.unauthorized(code: "device_revoked")
        let realtime = makeRealtime(
            server: server, clock: ManualClock(), authorizer: { _, _ throws(APIFailure) in throw revoked })
        let messages = StreamRecorder(await realtime.subscribe(thread: threadID))
        await realtime.start()
        let connection = await server.waitForConnection(0)
        await connection.serverSends(Frames.established(socketID: "1.1", activityTimeout: 30))
        _ = try await messages.next { $0 == .subscriptionFailed(revoked) }
        await realtime.stop()
    }

    @Test func aServerSubscriptionErrorGivesNil() async throws {
        let server = FakeWebSocketServer()
        let realtime = makeRealtime(
            server: server, clock: ManualClock(), authorizer: recordingAuthorizer(AuthCallRecorder()))
        let messages = StreamRecorder(await realtime.subscribe(thread: threadID))
        await realtime.start()
        let connection = await server.waitForConnection(0)
        await connection.serverSends(Frames.established(socketID: "1.1", activityTimeout: 30))
        await connection.serverSends(
            #"{"event":"pusher:subscription_error","channel":"private-thread.\#(threadID)","data":"{}"}"#)
        _ = try await messages.next { $0 == .subscriptionFailed(nil) }
        await realtime.stop()
    }

    @Test func unsubscribeLeavesBothChannelsAndEndsTheStream() async throws {
        let server = FakeWebSocketServer()
        let realtime = makeRealtime(
            server: server, clock: ManualClock(), authorizer: recordingAuthorizer(AuthCallRecorder()))
        let stream = await realtime.subscribe(thread: threadID)
        await realtime.start()
        let connection = await server.waitForConnection(0)
        await connection.serverSends(Frames.established(socketID: "1.1", activityTimeout: 30))
        await connection.waitForSent(2)
        await realtime.unsubscribe(thread: threadID)
        await connection.waitForSent(4)
        let sent = await connection.sent
        #expect(sent[2] == #"{"event":"pusher:unsubscribe","data":{"channel":"private-thread.\#(threadID)"}}"#)
        #expect(
            sent[3] == #"{"event":"pusher:unsubscribe","data":{"channel":"presence-thread-presence.\#(threadID)"}}"#)
        var count = 0
        for await _ in stream { count += 1 }  // returns only because the stream ended
        #expect(count >= 1)
        await realtime.stop()
    }

    @Test func aSecondSubscribeEndsTheFirstStream() async throws {
        let realtime = makeRealtime(
            server: FakeWebSocketServer(), clock: ManualClock(), authorizer: recordingAuthorizer(AuthCallRecorder()))
        let first = await realtime.subscribe(thread: threadID)
        _ = await realtime.subscribe(thread: threadID)
        for await _ in first {}
        await realtime.stop()
    }

    @Test func suspendAndResume() async throws {
        let server = FakeWebSocketServer()
        let clock = ManualClock()
        let realtime = makeRealtime(server: server, clock: clock, authorizer: recordingAuthorizer(AuthCallRecorder()))
        let messages = StreamRecorder(await realtime.subscribe(thread: threadID))
        await realtime.start()
        let first = await server.waitForConnection(0)
        await first.serverSends(Frames.established(socketID: "1.1", activityTimeout: 30))
        await first.waitForSent(2)
        await confirmBoth(first)
        _ = try await messages.next { $0 == .subscribed }
        await realtime.suspend()
        #expect(await first.isClosed)
        #expect(clock.sleeperDeadlines.isEmpty)
        let sent = await first.sent
        #expect(sent.suffix(2).allSatisfy { $0.contains("pusher:unsubscribe") })
        _ = try await messages.next { $0 == .connection(.offline) }
        #expect(await server.acceptedCount == 1)
        await realtime.resume()
        let second = await server.waitForConnection(1)
        await second.serverSends(Frames.established(socketID: "2.2", activityTimeout: 30))
        await second.waitForSent(2)
        await confirmBoth(second)
        _ = try await messages.next { $0 == .subscribed }
        await realtime.stop()
    }

    @Test func startAfterSuspendAndStopConnects() async {
        let server = FakeWebSocketServer()
        let clock = ManualClock()
        let realtime = makeRealtime(server: server, clock: clock, authorizer: recordingAuthorizer(AuthCallRecorder()))
        _ = await realtime.subscribe(thread: threadID)
        await realtime.start()
        let first = await server.waitForConnection(0)
        await first.serverSends(Frames.established(socketID: "1.1", activityTimeout: 30))
        await realtime.suspend()
        await realtime.stop()
        await realtime.start()
        _ = await server.waitForConnection(1)
        await realtime.stop()
    }

    @Test func streamsStartWithTheConnectionState() async throws {
        let realtime = makeRealtime(
            server: FakeWebSocketServer(), clock: ManualClock(), authorizer: recordingAuthorizer(AuthCallRecorder()))
        let messages = StreamRecorder(await realtime.subscribe(thread: threadID))
        #expect(try await messages.next { _ in true } == .connection(.offline))
        await realtime.stop()
    }
}
