import ActivityKit
import YakKit

/// The attributes of a thread's Live Activity. The type name is the push's `attributes-type`, so it is never renamed.
/// The content state is the YakKit type, whose shape is tested against the server's fixtures.
struct ThreadActivityAttributes: ActivityAttributes {
    typealias ContentState = ThreadActivityContentState

    /// The paired instance's address.
    let instance: String
    let threadId: String
    /// "Private thread" for a thread whose content may not go through Apple.
    let title: String
}
