import Foundation
import Testing

@testable import YakKit

private let now = Date(timeIntervalSince1970: 1_800_000_000)

private func show(_ extra: String) throws -> ThreadShow {
    var object = try #require(
        JSONSerialization.jsonObject(with: Scenarios.data("scenario-overview-thread-show")) as? [String: Any])
    let more = try #require(JSONSerialization.jsonObject(with: Data(extra.utf8)) as? [String: Any])
    object.merge(more) { $1 }
    return try JSONDecoder().decode(ThreadShow.self, from: JSONSerialization.data(withJSONObject: object))
}

@Suite struct OverviewExtrasDecodingTests {
    @Test func anOlderServerOmitsTheThreeFields() throws {
        let value = try decoded(ThreadShow.self, "scenario-overview-thread-show")
        #expect(value.sharedFiles == nil && value.runDetails == nil && value.brief == nil)
    }

    @Test func theServerAnswerDecodes() throws {
        let value = try JSONDecoder().decode(ThreadShow.self, from: Fixtures.data("thread"))
        #expect(value.runDetails?.runCount == 1 && value.runDetails?.costUsd == 1.25)
        #expect(value.sharedFiles == [])
        #expect(value.brief == nil)
    }

    @Test func aFileWithAnUnknownKindIsAPlainFileAndOneWithoutAPageIsDropped() throws {
        let value = try show(
            """
            {"sharedFiles": [
              {"id": "a", "name": "x.bin", "kind": "hologram", "sizeBytes": 5, "url": "https://yak.example.com/files/a"},
              {"id": "b", "name": "broken"},
              {"id": "c", "name": "c.csv", "kind": "csv", "sizeBytes": "big", "url": "https://yak.example.com/files/c",
               "sharedWithTeam": true}
            ]}
            """)
        let files = try #require(value.sharedFiles)
        #expect(files.map(\.id) == ["a", "c"])
        #expect(files[0].kind.rawValue == "hologram" && files[1].sizeBytes == 0 && files[1].sharedWithTeam)
    }

    @Test func runDetailsAndBriefTolerateWrongTypes() throws {
        let value = try show(
            """
            {"runDetails": {"runCount": 2, "costUsd": "free", "errorLog": 4}, "brief": {"text": "Do it", "kind": 7}}
            """)
        #expect(value.runDetails?.runCount == 2 && value.runDetails?.costUsd == 0 && value.runDetails?.errorLog == nil)
        #expect(value.brief?.text == "Do it" && value.brief?.kind == .general)
        let none = try show(#"{"runDetails": 5, "brief": {"kind": "implement"}}"#)
        #expect(none.runDetails == nil && none.brief == nil)
    }
}

@Suite struct OverviewFormatTests {
    @Test func bytesFollowTheWeb() {
        #expect(OverviewFormat.bytes(-5) == "0 B" && OverviewFormat.bytes(0) == "0 B")
        #expect(OverviewFormat.bytes(1023) == "1023 B" && OverviewFormat.bytes(1024) == "1 KB")
        #expect(OverviewFormat.bytes(18 * 1024 + 300) == "18 KB")
        #expect(OverviewFormat.bytes(1024 * 1024) == "1.0 MB" && OverviewFormat.bytes(1_572_864) == "1.5 MB")
        #expect(OverviewFormat.bytes(12 * 1024 * 1024) == "12 MB")
        #expect(OverviewFormat.bytes(Int.max) == "8796093022208 MB")
    }

    @Test func durationFollowsTheWeb() {
        #expect(OverviewFormat.duration(seconds: 0) == "0s" && OverviewFormat.duration(seconds: 59) == "59s")
        #expect(OverviewFormat.duration(seconds: 60) == "1m" && OverviewFormat.duration(seconds: 760) == "13m")
        #expect(OverviewFormat.duration(seconds: 3599) == "1h 0m" && OverviewFormat.duration(seconds: 3900) == "1h 5m")
        #expect(OverviewFormat.duration(seconds: 400_000) == "111h 7m" && OverviewFormat.duration(seconds: -3) == "0s")
    }

    @Test func dollarsKeepTwoDecimalsAndAreNeverGrouped() {
        #expect(OverviewFormat.dollars(0) == "$0.00" && OverviewFormat.dollars(1.84) == "$1.84")
        #expect(OverviewFormat.dollars(0.005) == "$0.01" || OverviewFormat.dollars(0.005) == "$0.00")
        #expect(OverviewFormat.dollars(1_234_567.891) == "$1234567.89")
        #expect(OverviewFormat.dollars(-2) == "$0.00" && OverviewFormat.dollars(.nan) == "$0.00")
    }

    @Test func ageIsCompact() {
        func age(_ seconds: Double) -> String {
            OverviewFormat.age(of: now.addingTimeInterval(-seconds), now: now)
        }
        #expect(age(2) == "now" && age(30) == "30s" && age(300) == "5m" && age(7200) == "2h" && age(200_000) == "2d")
        #expect(OverviewFormat.age(of: now.addingTimeInterval(60), now: now) == "now")
    }
}

@Suite struct SharedFileRowsTests {
    private func file(_ id: String, kind: String = "report", size: Int = 2048, created: String?, team: Bool = false)
        -> SharedFile
    {
        SharedFile(
            id: id, name: "\(id).html", kind: SharedFileKind(rawValue: kind), sizeBytes: size,
            url: "https://yak.example.com/files/\(id)", sharedWithTeam: team, createdAt: created)
    }

    @Test func newestFirstWithSizeAgeAndTeamState() {
        let rows = SharedFileRows.make(
            [
                file("old", kind: "csv", created: "2027-01-15T07:30:00+00:00"),
                file("new", kind: "image", size: 220_000, created: "2027-01-15T07:55:00+00:00", team: true),
            ], now: ISO8601DateFormatter().date(from: "2027-01-15T08:00:00Z") ?? now, navigation: nil)
        #expect(rows.map(\.id) == ["new", "old"])
        #expect(rows[0].detail == "215 KB \u{00B7} 5m" && rows[0].sharedWithTeam && rows[0].isImage)
        #expect(rows[0].icon == .image && rows[1].icon == .table && rows[1].detail == "2 KB \u{00B7} 30m")
    }

    @Test func unknownKindsGetAPlainIconAndAMissingDateKeepsTheSize() {
        let rows = SharedFileRows.make([file("a", kind: "hologram", created: "garbage")], now: now, navigation: nil)
        #expect(rows.first?.icon == .plain && rows.first?.detail == "2 KB" && rows.first?.age == nil)
    }

    @Test func nothingSharedIsNoRows() { #expect(SharedFileRows.make([], now: now, navigation: nil).isEmpty) }

    private let navigation = EmbedNavigationPolicy(instanceURL: URL(string: "https://yak.example.com")!)
    private let page = "https://yak.example.com/files/01HZX3K9AFILEREPORT0000001"

    @Test func anAddressOfTheInstancesSharedFilePageIsOpenable() {
        let rows = SharedFileRows.make([SharedFile(id: "x", name: "x", url: page)], now: now, navigation: navigation)
        #expect(rows.first?.url?.absoluteString == page)
    }

    @Test func aHostileOrForeignAddressShowsTheFileButCannotBeOpened() {
        let hostile = [
            "javascript:alert(1)", "file:///etc/passwd", "http://yak.example.com/files/01HZX3K9AFILEREPORT0000001",
            "https://evil.example.net/files/01HZX3K9AFILEREPORT0000001",
            "https://user:pw@yak.example.com/files/01HZX3K9AFILEREPORT0000001",
            "//yak.example.com/files/01HZX3K9AFILEREPORT0000001",
            "https://yak.example.com\\@evil.example.net/files/01HZX3K9AFILEREPORT0000001",
            "https://yak.example.com/files/..%2Fsettings", "https://yak.example.com/other/01HZX3K9AFILEREPORT0000001",
            "", " ", "not a url", "https://yak.example.com/files/" + String(repeating: "a", count: 3000),
        ]
        for address in hostile {
            let rows = SharedFileRows.make(
                [SharedFile(id: "x", name: "x.html", url: address)], now: now, navigation: navigation)
            #expect(rows.count == 1 && rows[0].url == nil, "\(address)")
        }
    }

    @Test func withoutAnInstanceNothingIsOpenable() {
        let rows = SharedFileRows.make([SharedFile(id: "x", name: "x", url: page)], now: now, navigation: nil)
        #expect(rows.first?.url == nil)
    }

    @Test func plainHTTPOnLoopbackCountsOnlyWhereTheAppAllowsIt() throws {
        let loopback = "http://127.0.0.1:8080/files/01HZX3K9AFILEREPORT0000001"
        let file = SharedFile(id: "x", name: "x", url: loopback)
        let allowed = EmbedNavigationPolicy(
            instanceURL: URL(string: "http://127.0.0.1:8080")!, allowsLoopbackHTTP: true)
        let refused = EmbedNavigationPolicy(instanceURL: URL(string: "http://127.0.0.1:8080")!)
        #expect(SharedFileRows.make([file], now: now, navigation: allowed).first?.url != nil)
        #expect(SharedFileRows.make([file], now: now, navigation: refused).first?.url == nil)
    }
}

@Suite struct RunDetailsPresentationTests {
    private func rows(_ details: ThreadRunDetails, running: Bool = false) -> [RunDetailRow] {
        guard case .rows(let rows, _) = RunDetailsPresentation.make(details, isRunning: running) else { return [] }
        return rows
    }

    @Test func nothingHasRun() {
        #expect(RunDetailsPresentation.make(ThreadRunDetails(), isRunning: false) == .empty)
    }

    @Test func aFinishedRunShowsEveryRowInTheWebsOrder() {
        let details = ThreadRunDetails(
            runCount: 3, stepCount: 47, attempts: "1 of 3", durationSeconds: 760, costUsd: 1.84, apiSpendUsd: 0.2,
            sessionId: "4f1c8a2b77e19e0a", startedAt: "2027-01-15T07:30:00Z", completedAt: "2027-01-15T07:43:00Z")
        let result = rows(details)
        #expect(result.map(\.kind) == [.turns, .attempts, .started, .completed, .duration, .cost, .session])
        #expect(result[0].value == .turns(runs: 3, steps: 47) && result[4].value == .text("13m"))
        #expect(result[5].value == .cost(total: "$1.84", api: "$0.20"))
        #expect(result[6].value == .session(short: "4f1c\u{2026}9e0a", full: "4f1c8a2b77e19e0a"))
    }

    @Test func aRunningThreadSaysStillRunningAndAFinishedOneWithoutADateOmitsTheRow() {
        let details = ThreadRunDetails(runCount: 1, stepCount: 2, startedAt: "2027-01-15T07:30:00Z")
        #expect(rows(details, running: true).contains { $0.kind == .completed && $0.value == .stillRunning })
        #expect(!rows(details).contains { $0.kind == .completed })
    }

    @Test func zeroValuesStayAndMissingOnesGoAway() {
        let result = rows(ThreadRunDetails(runCount: 1))
        #expect(result.map(\.kind) == [.turns, .duration, .cost])
        #expect(result[2].value == .cost(total: "$0.00", api: nil) && result[1].value == .text("0s"))
    }

    @Test func aShortSessionIdIsNotCut() {
        #expect(RunDetailsPresentation.shortSession("abc123") == "abc123")
        #expect(RunDetailsPresentation.shortSession("123456789012") == "123456789012")
    }

    @Test func aFailedRunCarriesItsErrorLog() {
        let details = ThreadRunDetails(runCount: 2, errorLog: "Exit 1 in the CI step", errorLogTruncated: true)
        guard case .rows(_, let log) = RunDetailsPresentation.make(details, isRunning: false) else {
            Issue.record("expected rows")
            return
        }
        #expect(log == .init(text: "Exit 1 in the CI step", isTruncated: true))
        let blank = ThreadRunDetails(runCount: 1, errorLog: "  \n")
        guard case .rows(_, let none) = RunDetailsPresentation.make(blank, isRunning: false) else { return }
        #expect(none == nil)
    }
}

@Suite struct BriefPresentationTests {
    private let parent = StackParent(id: "p", name: "move-search", title: "Move search to the new index")

    @Test func aShortBriefStaysOpen() throws {
        let brief = ThreadBrief(text: "Backfill the rows.", kind: .implement, model: "opus", branch: "yak/backfill")
        let value = try #require(BriefPresentation.make(brief, parent: parent))
        #expect(value.parentTitle == "Move search to the new index" && value.model == "Opus")
        #expect(!value.isCollapsible && value.branch == "yak/backfill")
    }

    @Test func aLongBriefOrOneWithManyLinesCollapses() throws {
        let long = ThreadBrief(text: String(repeating: "word ", count: 80))
        #expect(try #require(BriefPresentation.make(long, parent: nil)).isCollapsible)
        let lines = ThreadBrief(text: "a\nb\nc\nd\ne")
        #expect(try #require(BriefPresentation.make(lines, parent: nil)).isCollapsible)
        #expect(try #require(BriefPresentation.make(long, parent: nil)).parentTitle == nil)
    }

    @Test func noBriefOrAnEmptyOneShowsNothing() {
        #expect(BriefPresentation.make(nil, parent: parent) == nil)
        #expect(BriefPresentation.make(ThreadBrief(text: "  "), parent: parent) == nil)
    }

    @Test func theSectionsOfTheConversationNameTheGroups() {
        #expect(EmbedOverviewSection.run.group == .runDetails && EmbedOverviewSection.files.group == .files)
        #expect(EmbedOverviewSection.subthreads.group == .subThreads)
    }
}
