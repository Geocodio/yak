import Darwin
import Foundation
import QuickCore
import Security

/// Decides whether the process on the other end of an accepted socket may talk to the desktop link.
protocol PeerChecking: Sendable {
    func isAllowed(socket: Int32) -> Bool
}

/// A release build answers only the main window app signed by the same team: the peer's audit token (what the kernel
/// recorded at connect, not a pid that can be reused) is turned into a `SecCode` and checked against a code-signing
/// requirement. A debug build, which is signed by whoever builds it, accepts a peer of the same user instead. The
/// choice is made when the app is compiled; no setting, argument or message changes it.
struct PeerCheck: PeerChecking {
    private let requirement: String

    /// Nil when the main window's identifier is missing, or, in a release build, when the team or the identifier is not
    /// plain, so a build without them answers no one. A debug build checks the user only, so its team may be anything.
    init?(teamIdentifier: String?, shellBundleIdentifier: String?) {
        #if DEBUG
            guard shellBundleIdentifier != nil else { return nil }
            requirement = ""
        #else
            guard let teamIdentifier, let shellBundleIdentifier,
                PeerRequirement.isWellFormed(
                    teamIdentifier: teamIdentifier, shellBundleIdentifier: shellBundleIdentifier)
            else { return nil }
            requirement = PeerRequirement.string(
                teamIdentifier: teamIdentifier, shellBundleIdentifier: shellBundleIdentifier)
        #endif
    }

    func isAllowed(socket: Int32) -> Bool {
        #if DEBUG
            return Self.isSameUser(socket: socket)
        #else
            return Self.meets(requirement, socket: socket)
        #endif
    }

    /// `LOCAL_PEERCRED`: the credentials of the peer at connect. Same effective user as this process.
    static func isSameUser(socket: Int32) -> Bool {
        var credentials = xucred()
        var length = socklen_t(MemoryLayout<xucred>.size)
        guard getsockopt(socket, SOL_LOCAL, LOCAL_PEERCRED, &credentials, &length) == 0,
            credentials.cr_version == UInt32(XUCRED_VERSION)
        else { return false }
        return credentials.cr_uid == geteuid()
    }

    /// `LOCAL_PEERTOKEN` gives the peer's audit token; `SecCodeCopyGuestWithAttributes` with it names that exact
    /// process, and `SecCodeCheckValidity` checks its signature and the requirement. Any failure means no.
    static func meets(_ requirement: String, socket: Int32) -> Bool {
        var token = audit_token_t()
        var length = socklen_t(MemoryLayout<audit_token_t>.size)
        guard getsockopt(socket, SOL_LOCAL, LOCAL_PEERTOKEN, &token, &length) == 0,
            length == socklen_t(MemoryLayout<audit_token_t>.size)
        else { return false }
        let attributes = [kSecGuestAttributeAudit: Data(bytes: &token, count: MemoryLayout<audit_token_t>.size)]
        var code: SecCode?
        guard SecCodeCopyGuestWithAttributes(nil, attributes as CFDictionary, [], &code) == errSecSuccess, let code
        else { return false }
        var parsed: SecRequirement?
        guard SecRequirementCreateWithString(requirement as CFString, [], &parsed) == errSecSuccess, let parsed
        else { return false }
        return SecCodeCheckValidity(code, SecCSFlags(rawValue: 0), parsed) == errSecSuccess
    }
}
