import Foundation
import Testing
import YakKit

@testable import Yak

@MainActor
struct AppModelTests {
    private let files = InMemoryFileStore()

    /// Shows the Yak named "other", the last one that was paired.
    private func start(_ rig: PushRig) async throws -> AppModel {
        for yak in [rig.home, rig.other] {
            try files.write(
                Data("x".utf8), to: "\(InstanceFolders.offlineCopies(yak.id))/thread", protection: .untilFirstUnlock)
            try files.write(Data("x".utf8), to: "\(InstanceFolders.folder(yak.id))/note", protection: .untilFirstUnlock)
        }
        let transport = rig.transport
        let model = AppModel(
            instances: rig.instances, tokens: rig.tokens,
            makeClient: {
                APIClient(baseURL: $0, token: nil, transport: transport, appVersion: "1", systemDescription: "Test")
            },
            push: rig.push, files: files)
        await model.start()
        #expect(model.route == .yak(try #require(model.yaks.first { $0.id == rig.other.id })))
        return model
    }

    private func holdsNote(of yak: Instance) -> Bool {
        (try? files.read("\(InstanceFolders.folder(yak.id))/note")) != nil
    }

    @Test func aStartErasesTheConversationsThatTheOldAppSaved() async throws {
        let rig = try await PushRig()
        _ = try await start(rig)
        #expect((try? files.read("\(InstanceFolders.offlineCopies(rig.home.id))/thread")) == nil)
        #expect(holdsNote(of: rig.home))
    }

    @Test func aRemovedYakLeavesNothingAndTheNextOneShows() async throws {
        let rig = try await PushRig()
        let model = try await start(rig)
        await model.remove(rig.other)
        #expect(
            await rig.transport.recorded.contains { $0.route.hasPrefix("DELETE") && $0.host == "other.example.com" })
        #expect(try rig.tokens.token(for: rig.other.id) == nil)
        #expect(!holdsNote(of: rig.other))
        #expect(holdsNote(of: rig.home))
        #expect(model.yaks.map(\.id) == [rig.home.id])
        #expect(model.route == .yak(try #require(model.yaks.first)))
    }

    @Test func aYakThatForgotThisPhoneIsSignedOutAndStaysInTheList() async throws {
        let rig = try await PushRig()
        let model = try await start(rig)
        await rig.transport.on("GET me", status: 401, body: #"{"error":"device_revoked","message":"Removed."}"#)
        await model.refreshYaks()
        #expect(try rig.tokens.token(for: rig.other.id) == nil)
        #expect(!holdsNote(of: rig.other))
        #expect(model.shell?.notice == .signedOut)
        #expect(model.yaks.count == 2)
    }

    @Test func aLateRefusalOfTheOldSignInKeepsTheNewOne() async throws {
        let rig = try await PushRig()
        let model = try await start(rig)
        let (tokens, yak) = (rig.tokens, rig.other.id)
        await rig.transport.on("GET me", status: 401, body: #"{"error":"device_revoked","message":"Removed."}"#)
        await rig.transport.beforeAnswer(to: "GET me") { try? tokens.setToken("new", for: yak) }
        await model.refreshYaks()
        #expect(try rig.tokens.token(for: yak) == "new")
        #expect(holdsNote(of: rig.other))
        #expect(model.shell?.notice != .signedOut)
    }
}
