import Foundation
import QuickCore

/// The one source of the message of each state: the row under the field shows it and VoiceOver announces it.
enum ConnectCopy {
    static func message(for state: ConnectState) -> LocalizedStringResource? {
        switch state {
        case .empty: nil
        case .checking: LocalizedStringResource("Looking for Yak")
        case .found: LocalizedStringResource("Found Yak. This app works with it.")
        case .noAnswer: LocalizedStringResource("No answer from this address. Check your connection or VPN.")
        case .notYak:
            LocalizedStringResource("There is no Yak at this address. Use the address you open in the browser.")
        case .insecureAddress: LocalizedStringResource("Use an address that starts with https.")
        case .tooOld:
            LocalizedStringResource(
                "This Yak needs an update before this app works with it. Ask the person who runs it.")
        case .appTooOld:
            LocalizedStringResource(
                "This app is too old for this Yak. Install the newest version of this app, then try again.")
        case .opening: LocalizedStringResource("Opening your browser")
        case .waiting(let code):
            LocalizedStringResource("Approve this Mac in your browser. The code there must be **\(code)**.")
        case .finishing: LocalizedStringResource("Signing you in")
        case .ended: LocalizedStringResource("The sign-in was not approved in time. Start again when you are ready.")
        case .failed: LocalizedStringResource("The sign-in did not finish. Try again.")
        case .connected(let instance): LocalizedStringResource("Connected to \(instance.name).")
        }
    }

    /// The message as plain text, without the emphasis marks.
    static func announcement(for state: ConnectState) -> String? {
        message(for: state).map { String(localized: $0).replacingOccurrences(of: "**", with: "") }
    }
}
