import Foundation

#if canImport(os)
    import os
#endif

/// The two calls the store needs from `UserDefaults`.
public protocol KeyValueStore: Sendable {
    func data(forKey key: String) -> Data?
    func set(_ value: Data?, forKey key: String)
}

// Foundation on Linux marks UserDefaults as non-Sendable; Linux tests use the in-memory store.
#if canImport(Darwin)
    extension UserDefaults: KeyValueStore {
        public func set(_ value: Data?, forKey key: String) {
            set(value as Any?, forKey: key)
        }
    }
#endif

/// Logs a failure message (never stored content). Linux has no `os.Logger`, so it is a no-op there.
private func logFailure(_ message: String) {
    #if canImport(os)
        Logger(subsystem: "YakKit", category: "InstanceStore").error("\(message, privacy: .public)")
    #endif
}

public enum InstanceState: Equatable, Sendable {
    case ready, needsPairing
    /// The Keychain failed with something other than "no such item", for example while locked.
    case tokenUnreadable
}

public enum InstanceStoreError: Error, Equatable, Sendable {
    case unknownInstance
}

/// An instance whose place another person took, recorded until everything kept under the old id is erased.
public struct ReplacedInstance: Codable, Equatable, Sendable {
    public let old: UUID
    public let new: UUID
}

extension InstanceStore {
    /// Moves the stored list and the active instance id from `old` to `new` once. True when something moved.
    /// A list already in `new` wins and `old` is left as it is. A list in `old` that does not decode is left there.
    /// The new store is written before the old one is cleared, so a crash in between leaves both readable. The active id goes first and the list last.
    public static func moveStoredList(from old: any KeyValueStore, to new: any KeyValueStore) -> Bool {
        guard new.data(forKey: instancesKey) == nil, let list = old.data(forKey: instancesKey) else {
            return false
        }
        guard (try? JSONDecoder().decode([Instance].self, from: list)) != nil else {
            logFailure("Stored instance list does not decode, not moved")
            return false
        }
        let active = old.data(forKey: activeKey)
        // The list is the commit point: without it in `new`, a retry moves everything again.
        if let active { new.set(active, forKey: activeKey) }
        new.set(list, forKey: instancesKey)
        old.set(nil, forKey: instancesKey)
        old.set(nil, forKey: activeKey)
        return true
    }
}

public actor InstanceStore {
    fileprivate static let instancesKey = "instances.v1"
    fileprivate static let activeKey = "instances.active"
    private static let replacedKey = "instances.replaced"

    private let defaults: KeyValueStore
    private let tokens: TokenStore
    private let now: @Sendable () -> Date
    public nonisolated let build: PushBuild?
    private var instances: [Instance]
    /// True while the load filled tints that are not yet stored.
    private var hasUnstoredTints: Bool
    private var activeID: UUID?
    private var replaced: [ReplacedInstance]
    /// False when the stored list could not be decoded at load: the empty list then means "unreadable", not "nothing paired".
    public private(set) var isListReadable: Bool

    public init(
        defaults: KeyValueStore, tokens: TokenStore, now: @escaping @Sendable () -> Date,
        build: PushBuild? = nil
    ) {
        self.build = build
        self.defaults = defaults
        self.tokens = tokens
        self.now = now
        let loaded = Self.loadInstances(from: defaults)
        self.instances = loaded.instances
        self.hasUnstoredTints = loaded.filledTints
        self.isListReadable = loaded.isReadable
        self.activeID = defaults.data(forKey: Self.activeKey)
            .flatMap { String(data: $0, encoding: .utf8) }
            .flatMap(UUID.init(uuidString:))
        self.replaced = Self.loadReplaced(from: defaults)
    }

    private static func loadReplaced(from defaults: KeyValueStore) -> [ReplacedInstance] {
        guard let data = defaults.data(forKey: replacedKey) else { return [] }
        do { return try JSONDecoder().decode([ReplacedInstance].self, from: data) } catch {
            logFailure("Stored replaced instances are unreadable: \(type(of: error))")
            return []
        }
    }

    /// An unreadable list is treated as empty: the person pairs again instead of the app crashing.
    /// The failure is logged without any stored content.
    /// Instances without a known tint get one in stored order, in memory only, so every process agrees.
    private static func loadInstances(from defaults: KeyValueStore) -> (
        instances: [Instance], filledTints: Bool, isReadable: Bool
    ) {
        guard let data = defaults.data(forKey: instancesKey) else { return ([], false, true) }
        var instances: [Instance]
        do {
            instances = try JSONDecoder().decode([Instance].self, from: data)
        } catch {
            logFailure("Stored instance list is unreadable, starting empty: \(type(of: error))")
            return ([], false, false)
        }
        var filled = false
        for index in instances.indices where !(instances[index].tint?.isKnown ?? false) {
            instances[index].tint = InstanceTint.assign(
                for: instances[index].id, taken: knownTints(in: instances, except: index))
            filled = true
        }
        return (instances, filled, true)
    }

    private static func knownTints(in instances: [Instance], except index: Int) -> [InstanceTint] {
        instances.enumerated().compactMap { offset, instance in
            offset == index || !(instance.tint?.isKnown ?? false) ? nil : instance.tint
        }
    }

    /// Writes the list once when the load filled any tint, and does nothing otherwise. Only the app calls it, once
    /// at launch; extensions never do, so a load in another process never overwrites the app's list.
    public func persistMissingTints() throws {
        guard hasUnstoredTints else { return }
        try persistList()
    }

    /// Most recently used first.
    public func all() -> [Instance] {
        instances.sorted { $0.lastUsedAt > $1.lastUsedAt }
    }

    public func active() -> Instance? {
        instances.first { $0.id == activeID } ?? all().first
    }

    /// `.needsPairing` when the token is missing, `.tokenUnreadable` when reading it failed (for
    /// example the Keychain being locked before first unlock). The entry and its token are left
    /// untouched either way.
    public func state(of instance: UUID) -> InstanceState {
        do {
            guard let token = try tokens.token(for: instance), !token.isEmpty else {
                return .needsPairing
            }
            return .ready
        } catch {
            logFailure("Token read failed: \(type(of: error))")
            return .tokenUnreadable
        }
    }

    /// An entry with the same URL is replaced in place, so there is never a duplicate row.
    /// With `separatesPeople`, an entry of the same address that belongs to another person (or to nobody known) is
    /// replaced by a new instance with a new id, and the old entry and its token go in the same step, which also
    /// records the old id for `replacedInstances`. The id keys every draft, waiting task and cache, so the new person
    /// starts with none of them.
    @discardableResult
    public func add(
        url: URL, name: String, userName: String, token: String, id: UUID? = nil, userID: String? = nil,
        separatesPeople: Bool = false
    ) throws -> Instance {
        if separatesPeople, let old = instances.first(where: { $0.url == url }), old.userID != userID || userID == nil {
            return try replace(old, url: url, name: name, userName: userName, token: token, id: id, userID: userID)
        }
        let existingIndex = instances.firstIndex { $0.url == url }
        var instance =
            existingIndex.map { instances[$0] }
            ?? Instance(id: id ?? UUID(), url: url, name: name, userName: userName, lastUsedAt: now())
        instance.name = name
        instance.userName = userName
        instance.lastUsedAt = now()
        if let userID { instance.userID = userID }
        try tokens.setToken(token, for: instance.id)
        if let existingIndex {
            instances[existingIndex] = instance
        } else {
            instance.tint = InstanceTint.assign(for: instance.id, taken: instances.compactMap(\.tint))
            instances.append(instance)
        }
        activeID = instance.id
        try persist()
        return instance
    }

    private func replace(
        _ old: Instance, url: URL, name: String, userName: String, token: String, id: UUID?, userID: String?
    ) throws -> Instance {
        let instance = Instance(
            id: id ?? UUID(), url: url, name: name, userName: userName, lastUsedAt: now(), tint: old.tint,
            userID: userID)
        try tokens.setToken(token, for: instance.id)
        do { try tokens.removeToken(for: old.id) } catch {
            do { try tokens.removeToken(for: instance.id) } catch {
                logFailure("Token of a sign-in that was not stored stays in the Keychain: \(type(of: error))")
            }
            throw error
        }
        instances.removeAll { $0.id == old.id }
        instances.append(instance)
        activeID = instance.id
        // Before the list: a stop in between leaves a record of an id that is still in the list, which is dropped.
        replaced.append(ReplacedInstance(old: old.id, new: instance.id))
        persistReplaced()
        try persist()
        return instance
    }

    /// The replaced instances whose data is still to be erased, oldest first. An id that is in the list is never among
    /// them, and its record is dropped. Empty while the stored list is missing or does not decode, because then
    /// nothing tells which ids are in use; the records stay.
    public func replacedInstances() -> [ReplacedInstance] {
        guard let data = defaults.data(forKey: Self.instancesKey),
            let stored = try? JSONDecoder().decode([Instance].self, from: data)
        else { return [] }
        let present = Set(stored.map(\.id))
        if replaced.contains(where: { present.contains($0.old) }) {
            replaced.removeAll { present.contains($0.old) }
            persistReplaced()
        }
        return replaced
    }

    /// Call when everything kept under the old id is erased.
    public func forgetReplaced(_ old: UUID) {
        replaced.removeAll { $0.old == old }
        persistReplaced()
    }

    private func persistReplaced() {
        do {
            defaults.set(replaced.isEmpty ? nil : try JSONEncoder().encode(replaced), forKey: Self.replacedKey)
        } catch { logFailure("Replaced instances not stored: \(type(of: error))") }
    }

    /// Stores what `me` says. The person is filled in when not known yet and never changed: only a sign-in does that.
    public func update(_ instance: UUID, from me: Me) throws {
        guard let index = instances.firstIndex(where: { $0.id == instance }) else {
            throw InstanceStoreError.unknownInstance
        }
        instances[index].name = me.instance.name
        instances[index].userName = me.user.name
        if instances[index].userID == nil { instances[index].userID = me.user.id.value }
        instances[index].needsYouCount = me.needsYouCount
        let push = PushAvailability.make(me.push, build: build)
        instances[index].push = push
        instances[index].pushAvailable = (push == .available)
        instances[index].canonicalURL = InstanceAddress.normalize(me.instance.url)
        instances[index].previewHostSuffix = me.previewHostSuffix
        try persist()
    }

    /// The count the last unfiltered thread list reported, kept for the instance list and the app badge.
    public func setNeedsYouCount(_ instance: UUID, _ count: Int) throws {
        guard let index = instances.firstIndex(where: { $0.id == instance }) else {
            throw InstanceStoreError.unknownInstance
        }
        let clamped = max(0, count)
        guard instances[index].needsYouCount != clamped else { return }
        instances[index].needsYouCount = clamped
        try persist()
    }

    /// The sum over instances that can be used; one that needs pairing no longer asks for attention.
    public func badgeCount() -> Int {
        instances.filter { state(of: $0.id) == .ready }.reduce(0) { $0 + $1.needsYouCount }
    }

    public func setActive(_ instance: UUID) throws {
        guard let index = instances.firstIndex(where: { $0.id == instance }) else {
            throw InstanceStoreError.unknownInstance
        }
        instances[index].lastUsedAt = now()
        activeID = instance
        try persist()
    }

    /// Removes the token and keeps the entry, so the list offers "Pair again".
    public func markRevoked(_ instance: UUID) throws {
        guard instances.contains(where: { $0.id == instance }) else {
            throw InstanceStoreError.unknownInstance
        }
        try tokens.removeToken(for: instance)
    }

    /// Removes the token only while the stored one is the token the revoked request carried, in one step on the
    /// store, so a sign-in that is being stored cannot be deleted by the answer to the old one. No stored token and a
    /// token that cannot be read count as revoked. False when a different token is stored.
    public func markRevoked(_ instance: UUID, ifTokenIs token: String) throws -> Bool {
        guard instances.contains(where: { $0.id == instance }) else {
            throw InstanceStoreError.unknownInstance
        }
        if let stored = (try? tokens.token(for: instance)) ?? nil, !stored.isEmpty, stored != token { return false }
        try tokens.removeToken(for: instance)
        return true
    }

    public func remove(_ instance: UUID) throws {
        try tokens.removeToken(for: instance)
        instances.removeAll { $0.id == instance }
        if activeID == instance { activeID = nil }
        try persist()
    }

    private func persistList() throws {
        defaults.set(try JSONEncoder().encode(instances), forKey: Self.instancesKey)
        hasUnstoredTints = false
        isListReadable = true
    }

    private func persist() throws {
        try persistList()
        defaults.set(activeID.map { Data($0.uuidString.utf8) }, forKey: Self.activeKey)
    }
}
