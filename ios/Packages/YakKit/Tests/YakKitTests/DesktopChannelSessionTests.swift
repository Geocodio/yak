import Foundation
import Testing

@testable import YakKit

#if canImport(FoundationNetworking)
    import FoundationNetworking
#endif

private final class MemoryDefaults: KeyValueStore, @unchecked Sendable {
    private let lock = NSLock()
    private var values: [String: Data] = [:]
    func data(forKey key: String) -> Data? { lock.withLock { values[key] } }
    func set(_ value: Data?, forKey key: String) { lock.withLock { values[key] = value } }
}

private struct Rig {
    let session: InstanceSession
    let server: FakeWebSocketServer
    let clock: ManualClock
}

private func makeRig() async throws -> Rig {
    let clock = ManualClock()
    let tokens = InMemoryTokenStore()
    let instances = InstanceStore(defaults: MemoryDefaults(), tokens: tokens, now: { clock.now() })
    let instance = try await instances.add(
        url: URL(string: "https://example.test")!, name: "Example", userName: "Person", token: "test-token")
    let server = FakeWebSocketServer()
    let environment = SessionEnvironment(
        http: ScriptedTransport(), webSockets: server, files: InMemoryFileStore(), clock: clock, makeID: UUID.init,
        appVersion: "1.0.0", systemDescription: "Test", allowsInsecureRealtime: false)
    return Rig(
        session: InstanceSession(instance: instance, instances: instances, tokens: tokens, environment: environment),
        server: server, clock: clock)
}

private func makeClient(_ rig: Rig) -> RealtimeClient {
    RealtimeClient(
        configuration: RealtimeConfiguration(
            Me.Realtime(host: "ws.example.test", key: "reverb-key", port: 443, scheme: "https"), appVersion: "1.0.0"),
        connector: rig.server,
        authorizer: { socket, _ throws(APIFailure) in
            ChannelAuthorization(auth: "reverb-key:\(socket)", channelData: nil)
        },
        clock: rig.clock)
}

private func connect(_ client: RealtimeClient, _ rig: Rig, index: Int, socketID: String) async -> FakeConnection {
    await client.start()
    let connection = await rig.server.waitForConnection(index)
    await connection.serverSends(Frames.established(socketID: socketID, activityTimeout: 30))
    return connection
}

private func channels(_ connection: FakeConnection, event: String) async -> [String] {
    await connection.sent.compactMap { text in
        guard let frame = PusherFrame.decode(text), frame.event == event, let data = frame.data?.data(using: .utf8),
            let object = try? JSONSerialization.jsonObject(with: data) as? [String: String]
        else { return nil }
        return object["channel"]
    }
}

@Suite struct DesktopChannelSessionTests {
    @Test func aChannelNameChangeMovesTheSubscriptionAndNilLeaves() async throws {
        let rig = try await makeRig()
        let client = makeClient(rig)
        let messages = StreamRecorder(await rig.session.desktopEvents())
        let connection = await connect(client, rig, index: 0, socketID: "1.1")
        await rig.session.bindDesktopChannel("private-desktop.1", on: client)
        await connection.waitForSent(1)
        await connection.serverSends(Frames.subscribed("private-desktop.1"))
        _ = try await messages.next { $0 == .subscribed }
        await rig.session.bindDesktopChannel("private-desktop.2", on: client)
        await connection.waitForSent(3)
        #expect(await channels(connection, event: "pusher:unsubscribe") == ["private-desktop.1"])
        #expect(await channels(connection, event: "pusher:subscribe") == ["private-desktop.1", "private-desktop.2"])
        await rig.session.bindDesktopChannel(nil, on: client)
        await connection.waitForSent(4)
        #expect(await channels(connection, event: "pusher:unsubscribe") == ["private-desktop.1", "private-desktop.2"])
        await client.stop()
        await rig.session.stop()
    }

    @Test func aNewClientSubscribesAgainAndTheStreamKeepsFlowing() async throws {
        let rig = try await makeRig()
        let first = makeClient(rig)
        let second = makeClient(rig)
        let messages = StreamRecorder(await rig.session.desktopEvents())
        let firstConnection = await connect(first, rig, index: 0, socketID: "1.1")
        await rig.session.bindDesktopChannel("private-desktop.1", on: first)
        await firstConnection.waitForSent(1)
        await first.stop()
        let secondConnection = await connect(second, rig, index: 1, socketID: "2.2")
        await rig.session.bindDesktopChannel("private-desktop.1", on: second)
        await secondConnection.waitForSent(1)
        await secondConnection.serverSends(Frames.subscribed("private-desktop.1"))
        _ = try await messages.next { $0 == .subscribed }
        await second.stop()
        await rig.session.stop()
    }

    @Test func aNewReaderGetsTheLastConnectionAndSubscribedAtOnce() async throws {
        let rig = try await makeRig()
        let client = makeClient(rig)
        let first = StreamRecorder(await rig.session.desktopEvents())
        let connection = await connect(client, rig, index: 0, socketID: "1.1")
        await rig.session.bindDesktopChannel("private-desktop.1", on: client)
        await connection.waitForSent(1)
        await connection.serverSends(Frames.subscribed("private-desktop.1"))
        _ = try await first.next { $0 == .subscribed }
        let second = StreamRecorder(await rig.session.desktopEvents())
        _ = try await second.next { $0 == .connection(.live) }
        _ = try await second.next { $0 == .subscribed }
        await client.stop()
        await rig.session.stop()
    }

    @Test func aBindForARunThatEndedKeepsNothing() async throws {
        let rig = try await makeRig()
        let client = makeClient(rig)
        _ = await connect(client, rig, index: 0, socketID: "1.1")
        await rig.session.bindDesktopChannel("private-desktop.1", on: client, run: -1)
        #expect(await rig.session.desktopSubscribed == nil)
        await rig.session.bindDesktopChannel("private-desktop.1", on: client)
        #expect(await rig.session.desktopSubscribed?.name == "private-desktop.1")
        await client.stop()
        await rig.session.stop()
    }

    @Test func aForbiddenAnswerOnTheDesktopChannelDoesNotEndTheSession() throws {
        for code in ["wrong_device_kind", "forbidden"] {
            let url = URL(string: "https://example.test/api/app/v1/broadcasting/auth")!
            let response = HTTPURLResponse(url: url, statusCode: 403, httpVersion: nil, headerFields: nil)!
            let body = Data(#"{"error":"\#(code)","message":"No.","details":{}}"#.utf8)
            #expect(SessionTransport.signal(data: body, response: response) == nil)
        }
    }

    @Test func stoppingTheSessionEndsTheStream() async throws {
        let rig = try await makeRig()
        let stream = await rig.session.desktopEvents()
        await rig.session.stop()
        var iterator = stream.makeAsyncIterator()
        while await iterator.next() != nil {}
    }
}
