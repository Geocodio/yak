import Testing

@testable import QuickCore
@testable import YakKit

struct RepositoryMentionTests {
    private func mention(_ text: String, caretAfter marker: String? = nil) -> RepositoryMention.Mention? {
        let caret = marker.flatMap { text.range(of: $0)?.upperBound } ?? text.endIndex
        return RepositoryMention.find(in: text, caret: caret)
    }

    @Test func anAtAtTheStartOpensTheList() {
        let found = mention("@")
        #expect(found?.query == "")
        #expect(found?.start == "@".startIndex)
    }

    @Test func anAtAfterASpaceOrALineBreakOpensTheList() {
        #expect(mention("Fix the footer in @ex")?.query == "ex")
        #expect(mention("Fix it\n@ex")?.query == "ex")
    }

    @Test func anAtInsideAnAddressDoesNot() {
        #expect(mention("Mail person@example.test") == nil)
        #expect(mention("a @b@c") == nil)
    }

    @Test func aSpaceAfterTheQueryClosesTheList() {
        #expect(mention("Fix @example/web now") == nil)
    }

    @Test func theCaretDecidesNotTheEndOfTheText() {
        let text = "Fix @ex and more"
        let found = mention(text, caretAfter: "@ex")
        #expect(found?.query == "ex")
        #expect(text[found!.start] == "@")
    }

    @Test func anEmojiOrAComposedCharacterBeforeTheAtIsPartOfAWord() {
        #expect(mention("\u{1F642}@ex") == nil)
        #expect(mention("e\u{301}@ex") == nil)
        #expect(mention("\u{1F642} @ex")?.query == "ex")
        #expect(mention("e\u{301} @ex")?.query == "ex")
    }

    @Test func aCaretInTheMiddleOfMultiByteTextFindsItsMention() {
        let text = "\u{65E5}\u{672C} @ex \u{8A9E}\u{1F642}"
        let found = mention(text, caretAfter: "@ex")
        #expect(found?.query == "ex")
        #expect(text[found!.end...].hasPrefix(" "))
    }

    @Test func aRepositoryThatIsAttachedUnderOtherCaseIsNotAddedAgain() throws {
        let options = panelOptions(repos: ["example/web", "example/api"])
        var form = NewThreadForm(options: options, saved: nil, lastUsedRepo: "example/web", linkRepo: nil)
        let text = "Fix @"
        let result = RepositoryMention.pick(
            "Example/Web", mention: try #require(mention(text)), text: text, form: form, options: options)
        form = result.form
        #expect(form.repo == "example/web" && form.extraRepositories.isEmpty)
    }

    private let options = panelOptions(repos: ["example/web", "example/api", "example/docs"])
    private func form() -> NewThreadForm {
        NewThreadForm(options: options, saved: nil, lastUsedRepo: "example/docs", linkRepo: nil)
    }

    @Test func thePickedTextIsTheSlugWithASpaceAfterIt() throws {
        let text = "Fix @ex"
        let found = try #require(mention(text))
        let result = RepositoryMention.pick(
            "example/web", mention: found, text: text, form: form(), options: options)
        #expect(result.text == "Fix @example/web ")
        #expect(result.caret == result.text.endIndex)
    }

    @Test func aSpaceThatFollowsIsNotDoubled() throws {
        let text = "Fix @ex now"
        let found = try #require(mention(text, caretAfter: "@ex"))
        let result = RepositoryMention.pick(
            "example/web", mention: found, text: text, form: form(), options: options)
        #expect(result.text == "Fix @example/web now")
        #expect(result.text[result.caret...] == "now")
    }

    @Test func theFirstPickedRepositoryBecomesTheThreadsRepository() throws {
        let text = "Fix @"
        let result = RepositoryMention.pick(
            "example/web", mention: try #require(mention(text)), text: text, form: form(), options: options)
        #expect(result.form.repo == "example/web")
        #expect(result.form.extraRepositories.isEmpty)
    }

    @Test func theNextOnesAreAddedWithTheRoleChanges() throws {
        var text = "Fix @"
        var current = form()
        for slug in ["example/web", "example/api"] {
            let result = RepositoryMention.pick(
                slug, mention: try #require(mention(text)), text: text, form: current, options: options)
            text = result.text + "and @"
            current = result.form
        }
        #expect(current.repo == "example/web")
        #expect(current.extraRepositories.map(\.repo) == ["example/api"])
        #expect(current.extraRepositories.map(\.role) == ["changes"])
    }

    @Test func pickingOneTwiceAddsNothing() throws {
        var text = "Fix @"
        var current = form()
        for _ in 0..<3 {
            let result = RepositoryMention.pick(
                "example/web", mention: try #require(mention(text)), text: text, form: current, options: options)
            text = result.text + "@"
            current = result.form
        }
        #expect(current.repo == "example/web")
        #expect(current.extraRepositories.isEmpty)
    }

    @Test func atTheLimitAPickInsertsNothingAndAttachesNothing() throws {
        let slugs = (1...8).map { "example/r\($0)" }
        let many = panelOptions(repos: slugs)
        var text = "@"
        var current = NewThreadForm(options: many, saved: nil, lastUsedRepo: nil, linkRepo: nil)
        for slug in slugs.prefix(RepositoryMention.maxRepositories) {
            #expect(!RepositoryMention.isFull(form: current, text: text))
            let result = RepositoryMention.pick(
                slug, mention: try #require(RepositoryMention.find(in: text, caret: text.endIndex)), text: text,
                form: current, options: many)
            text = result.text + "@"
            current = result.form
        }
        #expect(1 + current.extraRepositories.count == RepositoryMention.maxRepositories)
        #expect(RepositoryMention.isFull(form: current, text: text))
        let refused = RepositoryMention.pick(
            "example/r7", mention: try #require(RepositoryMention.find(in: text, caret: text.endIndex)), text: text,
            form: current, options: many)
        #expect(refused.text == text && refused.form == current)
        #expect(!refused.text.contains("example/r7"))
        // The ones that are attached can still be picked, so the list offers them.
        #expect(RepositoryMention.isAttached("Example/R1", form: current))
        #expect(RepositoryMention.isAttached("example/r6", form: current))
        #expect(!RepositoryMention.isAttached("example/r7", form: current))
        let again = RepositoryMention.pick(
            "example/r2", mention: try #require(RepositoryMention.find(in: text, caret: text.endIndex)), text: text,
            form: current, options: many)
        #expect(again.text.hasSuffix("@example/r2 ") && again.form == current)
    }
}
