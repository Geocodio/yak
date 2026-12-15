import Foundation
import YakKit

/// The `@repository` of the text, with the rule of `findAtMention` in the web's `AtRepositoryMenu.tsx`.
public enum RepositoryMention {
    /// The most repositories one task may name: the main one and the ones next to it.
    public static let maxRepositories = 6

    /// The `@query` the caret sits in. `start` is the index of the `@`, `end` is the caret.
    public struct Mention: Equatable, Sendable {
        public let start: String.Index
        public let end: String.Index
        public let query: String
    }

    /// The mention that the caret ends: it starts the text or follows whitespace, and holds no whitespace or second
    /// `@` itself, so an address such as `person@example.test` is no mention.
    public static func find(in text: String, caret: String.Index) -> Mention? {
        var index = caret
        while index > text.startIndex {
            let previous = text.index(before: index)
            let character = text[previous]
            if character == "@" {
                if previous > text.startIndex, !text[text.index(before: previous)].isWhitespace { return nil }
                return Mention(start: previous, end: caret, query: String(text[index..<caret]))
            }
            if character.isWhitespace { return nil }
            index = previous
        }
        return nil
    }

    /// Completes the mention to `@owner/name` and a space and puts the caret behind the space. The first repository
    /// named in the text becomes the task's repository; the next ones are added next to it with the role `changes`,
    /// up to `maxRepositories`. A repository that is attached already changes nothing but the text.
    public static func pick(
        _ slug: String, mention: Mention, text: String, form: NewThreadForm, options: NewThreadOptions
    ) -> (text: String, caret: String.Index, form: NewThreadForm) {
        let isAttached = isAttached(slug, form: form)
        // A repository that cannot be attached is not written into the text either.
        if !isAttached, isFull(form: form, text: text) { return (text, mention.end, form) }
        let before = String(text[..<mention.start]) + "@" + slug
        let rest = String(text[mention.end...])
        let next = before + (rest.hasPrefix(" ") ? rest : " " + rest)
        let caret = next.index(next.startIndex, offsetBy: before.count + 1)
        var form = form
        if !isAttached {
            if let repo = form.repo, isMentioned(repo, in: text) {
                form.addExtraRepository(slug, role: "changes")
            } else {
                form.selectRepository(slug, options: options)
            }
        }
        return (next, caret, form)
    }

    /// True when the task holds the repository already, as its own or an added one, in any case.
    public static func isAttached(_ slug: String, form: NewThreadForm) -> Bool {
        let isSame = { (other: String) in other.caseInsensitiveCompare(slug) == .orderedSame }
        return form.repo.map(isSame) == true || form.extraRepositories.contains { isSame($0.repo) }
    }

    /// True when the text names the task's repository and the task holds `maxRepositories` already, so another
    /// mention cannot be attached.
    public static func isFull(form: NewThreadForm, text: String) -> Bool {
        guard let repo = form.repo, isMentioned(repo, in: text) else { return false }
        return form.extraRepositories.count + 1 >= maxRepositories
    }

    /// True when the text names the repository as `@owner/name`, whatever the case.
    static func isMentioned(_ slug: String, in text: String) -> Bool {
        let pattern = "(?<=^|\\s)@" + NSRegularExpression.escapedPattern(for: slug) + "(?![\\w-])"
        return text.range(of: pattern, options: [.regularExpression, .caseInsensitive]) != nil
    }
}
