import Foundation
import Testing

@testable import YakKit

private final class MemoryDefaults: KeyValueStore, @unchecked Sendable {
    private let lock = NSLock()
    private var values: [String: Data] = [:]
    func data(forKey key: String) -> Data? { lock.withLock { values[key] } }
    func set(_ value: Data?, forKey key: String) { lock.withLock { values[key] = value } }
}

private let address = URL(string: "https://yak.example.test")!

@Suite struct InstanceStorePeopleTests {
    private func makeStore() -> (InstanceStore, InMemoryTokenStore) {
        let tokens = InMemoryTokenStore()
        return (InstanceStore(defaults: MemoryDefaults(), tokens: tokens, now: { Date() }), tokens)
    }

    @Test func theSamePersonKeepsTheInstance() async throws {
        let (store, tokens) = makeStore()
        let first = try await store.add(
            url: address, name: "Yak", userName: "Sam", token: "one", userID: "7", separatesPeople: true)
        let again = try await store.add(
            url: address, name: "Yak", userName: "Sam", token: "two", userID: "7", separatesPeople: true)
        #expect(again.id == first.id)
        #expect(await store.all().count == 1)
        #expect(try tokens.token(for: first.id) == "two")
        #expect(again.userID == "7")
    }

    @Test func anotherPersonGetsANewInstanceAndTheOldOneAndItsTokenGo() async throws {
        let (store, tokens) = makeStore()
        let first = try await store.add(
            url: address, name: "Yak", userName: "Sam", token: "one", userID: "7", separatesPeople: true)
        let second = try await store.add(
            url: address, name: "Yak", userName: "Alex", token: "two", userID: "8", separatesPeople: true)
        #expect(second.id != first.id)
        #expect(await store.all().map(\.id) == [second.id])
        #expect(try tokens.token(for: first.id) == nil)
        #expect(try tokens.token(for: second.id) == "two")
        #expect(second.tint == first.tint)
    }

    @Test func anEntryWithoutAKnownPersonIsReplacedToo() async throws {
        let (store, _) = makeStore()
        let first = try await store.add(url: address, name: "Yak", userName: "Sam", token: "one")
        let second = try await store.add(
            url: address, name: "Yak", userName: "Sam", token: "two", userID: "7", separatesPeople: true)
        #expect(second.id != first.id)
        #expect(await store.all().count == 1)
    }

    @Test func thePhoneKeepsTheInstanceWhoeverSignsIn() async throws {
        let (store, tokens) = makeStore()
        let first = try await store.add(
            url: address, name: "Yak", userName: "Sam", token: "one", userID: "7")
        let second = try await store.add(
            url: address, name: "Yak", userName: "Alex", token: "two", userID: "8")
        #expect(second.id == first.id)
        #expect(try tokens.token(for: first.id) == "two")
    }

    @Test func aRefusedRemovalOfTheOldTokenChangesNothing() async throws {
        let tokens = RefusingTokens()
        let store = InstanceStore(defaults: MemoryDefaults(), tokens: tokens, now: { Date() })
        let first = try await store.add(
            url: address, name: "Yak", userName: "Sam", token: "one", userID: "7", separatesPeople: true)
        tokens.refusesRemoval = true
        await #expect(throws: (any Error).self) {
            try await store.add(
                url: address, name: "Yak", userName: "Alex", token: "two", userID: "8", separatesPeople: true)
        }
        #expect(await store.all().map(\.id) == [first.id])
        #expect(try tokens.token(for: first.id) == "one")
    }
}

private final class RefusingTokens: TokenStore, @unchecked Sendable {
    private let inner = InMemoryTokenStore()
    var refusesRemoval = false
    struct Refused: Error {}
    func token(for instance: UUID) throws -> String? { try inner.token(for: instance) }
    func setToken(_ token: String, for instance: UUID) throws { try inner.setToken(token, for: instance) }
    func removeToken(for instance: UUID) throws {
        if refusesRemoval { throw Refused() }
        try inner.removeToken(for: instance)
    }
}
