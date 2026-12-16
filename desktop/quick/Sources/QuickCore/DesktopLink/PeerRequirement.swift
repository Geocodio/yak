import Foundation

/// The code-signing requirement a peer on the desktop socket must meet: Apple-issued certificate chain, signed by the
/// team, and the main window app's identifier. Nothing else is let in.
public enum PeerRequirement {
    public static func string(teamIdentifier: String, shellBundleIdentifier: String) -> String {
        #"anchor apple generic and certificate leaf[subject.OU] = "\#(teamIdentifier)" and identifier "\#(shellBundleIdentifier)""#
    }

    /// True when both values are plain: a team identifier of letters and digits, a bundle identifier of letters,
    /// digits, dots and hyphens. A value with a quote, a space or an unresolved build setting would change the
    /// requirement, so it is refused before it is built.
    public static func isWellFormed(teamIdentifier: String, shellBundleIdentifier: String) -> Bool {
        let letters = CharacterSet(charactersIn: "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789")
        let identifierCharacters = letters.union(CharacterSet(charactersIn: ".-"))
        return !teamIdentifier.isEmpty && !shellBundleIdentifier.isEmpty
            && teamIdentifier.unicodeScalars.allSatisfy(letters.contains)
            && shellBundleIdentifier.unicodeScalars.allSatisfy(identifierCharacters.contains)
    }
}
