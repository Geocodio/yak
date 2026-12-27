import Foundation

/// Lets one web view of a Yak sign in at a time. All of them share one session cookie, and every sign-in ends the
/// session before it, so two at once would sign each other out.
@MainActor
public final class ShellSignInTurns {
    public enum Turn: Equatable, Sendable {
        /// Ask for a code and redeem it, then call `end`.
        case signIn
        /// Another web view signed in since this one last looked, so its page loads without a code.
        case load
        /// Another web view signs in now. The closure runs when it is done.
        case wait
    }

    private var signIns = 0
    private var holder: UUID?
    /// The number of sign-ins that each web view knows about.
    private var known: [UUID: Int] = [:]
    private var waiting: [(webView: UUID, whenFree: () -> Void)] = []

    public init() {}

    /// A web view starts with the session as it is now.
    public func join(_ webView: UUID) { known[webView] = signIns }

    /// What a web view does when its page turns out to be the login page.
    public func landedOnLogin(_ webView: UUID, whenFree: @escaping () -> Void) -> Turn {
        if let holder, holder != webView {
            waiting.removeAll { $0.webView == webView }
            waiting.append((webView, whenFree))
            return .wait
        }
        if known[webView, default: 0] < signIns {
            known[webView] = signIns
            return .load
        }
        holder = webView
        return .signIn
    }

    /// The web view is done with its turn, or no longer waits for one.
    public func end(_ webView: UUID, signedIn: Bool = false) {
        waiting.removeAll { $0.webView == webView }
        guard holder == webView else { return }
        holder = nil
        if signedIn {
            signIns += 1
            known[webView] = signIns
        }
        let free = waiting
        waiting = []
        for entry in free { entry.whenFree() }
    }

    public func leave(_ webView: UUID) {
        end(webView)
        known[webView] = nil
    }
}
