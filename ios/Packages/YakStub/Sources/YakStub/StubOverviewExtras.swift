import Foundation

/// The Overview's answers that ride on the thread answer: the shared files, the run details and the brief of a
/// sub-thread, in the shape of the server's thread answer. A scenario that names none of them plays an older server.
extension StubOverview {
    static let extrasScenarioNames = [
        "overview-files", "overview-files-one", "overview-files-kinds", "overview-files-none", "overview-run",
        "overview-run-running", "overview-run-failed", "overview-run-none", "overview-run-big", "overview-brief",
        "overview-brief-long", "overview-brief-none", "overview-extras", "overview-files-two", "overview-extras-stack",
        "overview-extras-slow",
    ]

    /// The scenarios that keep the root thread's sub-threads, which the others leave out so the pane stays short.
    static let stackfulScenarioNames = ["overview-extras-stack", "overview-extras-slow"]

    static let longBrief =
        "Write the migration that copies the search rows into the new index table, in batches of 1,000. "
        + "Do not touch the query code.\n\nKeep the old table until the backfill has run twice without a diff. "
        + "Report the row counts of both tables after each pass and stop at the first mismatch. "
        + "Leave a note in the pull request about how long a full pass takes."

    /// Puts the scenario's shared files, run details and brief on the thread answer; a sub-thread gets the brief.
    static func applyExtras(to show: inout [String: Any], scenario: String, isChild: Bool, baseURL: String) {
        guard extrasScenarioNames.contains(scenario) else { return }
        let now = Date()
        func ago(_ seconds: TimeInterval) -> String {
            ISO8601DateFormatter().string(from: now.addingTimeInterval(-seconds))
        }
        func file(_ id: String, _ name: String, _ kind: String, _ size: Int, age: TimeInterval, team: Bool = false)
            -> [String: Any]
        {
            [
                "id": id, "name": name, "kind": kind, "sizeBytes": size, "url": "\(baseURL)/files/\(id)",
                "sharedWithTeam": team, "anchorSequence": NSNull(), "createdAt": ago(age), "updatedAt": NSNull(),
                "versions": [],
            ]
        }
        let report = file("01HZX3K9AFILEREPORT0000001", "Retry report.html", "report", 18_432, age: 330)
        let image = file(
            "01HZX3K9AFILEIMAGE00000002", "timeouts-before-after.png", "image", 225_280, age: 750, team: true)
        let table = file("01HZX3K9AFILETABLE00000003", "failed-rows.csv", "csv", 4096, age: 7200)
        switch scenario {
        case "overview-files", "overview-extras", "overview-extras-stack", "overview-extras-slow":
            show["sharedFiles"] = [report, image, table]
        case "overview-files-two": show["sharedFiles"] = [report, image]
        case "overview-files-one": show["sharedFiles"] = [report]
        case "overview-files-kinds":
            show["sharedFiles"] = [
                file("01HZX3K9AFILEPDF0000000004", "invoice.pdf", "pdf", 1_572_864, age: 90_000),
                file("01HZX3K9AFILETEXT000000005", "notes.txt", "text", 512, age: 200),
                file("01HZX3K9AFILEOTHER00000006", "model.bin", "hologram", 12_582_912, age: 8000, team: true),
            ]
        case "overview-files-none": show["sharedFiles"] = [[String: Any]]()
        default: break
        }
        var details: [String: Any] = [
            "runCount": 3, "stepCount": 47, "attempts": "1 of 3", "durationSeconds": 760, "costUsd": 1.84,
            "apiSpendUsd": 0.2, "sessionId": "4f1c8a2b77e19e0a", "startedAt": ago(2400), "completedAt": ago(1500),
            "errorLog": NSNull(), "errorLogTruncated": false,
        ]
        switch scenario {
        case "overview-run", "overview-extras", "overview-extras-stack", "overview-extras-slow":
            show["runDetails"] = details
        case "overview-run-running":
            details["completedAt"] = NSNull()
            show["runDetails"] = details
            update(&show, "thread") { $0["runnerState"] = "busy" }
            update(&show, "composer") { $0["state"] = "working" }
        case "overview-run-failed":
            details["runCount"] = 2
            details["stepCount"] = 31
            details["attempts"] = NSNull()
            details["durationSeconds"] = 482
            details["costUsd"] = 0.96
            details["apiSpendUsd"] = 0
            details["sessionId"] = NSNull()
            details["errorLog"] = "Exit 1 in the CI step\nnpm ERR! Test failed. See above for more details."
            show["runDetails"] = details
        case "overview-run-none":
            show["runDetails"] = [
                "runCount": 0, "stepCount": 0, "attempts": NSNull(), "durationSeconds": 0, "costUsd": 0,
                "apiSpendUsd": 0, "sessionId": NSNull(), "startedAt": NSNull(), "completedAt": NSNull(),
                "errorLog": NSNull(), "errorLogTruncated": false,
            ]
        case "overview-run-big":
            details["runCount"] = 120
            details["stepCount"] = 98_765
            details["durationSeconds"] = 400_000
            details["costUsd"] = 12_345.678
            details["apiSpendUsd"] = 1_000.5
            show["runDetails"] = details
        default: break
        }
        show["modelLabels"] = ["opus": "Opus 5.5", "sonnet": "Sonnet 5.5"]
        guard isChild else { return }
        let brief: [String: Any] = [
            "text": scenario == "overview-brief-long"
                ? longBrief : "Write the migration that copies the search rows into the new index table.",
            "kind": "implement", "model": "opus", "effort": "high", "startedAt": ago(3600),
            "branch": "yak/search-backfill",
        ]
        switch scenario {
        case "overview-brief", "overview-brief-long": show["brief"] = brief
        case "overview-brief-none": show["brief"] = NSNull()
        default: break
        }
    }

    private static func update(_ show: inout [String: Any], _ key: String, _ change: (inout [String: Any]) -> Void) {
        var inner = show[key] as? [String: Any] ?? [:]
        change(&inner)
        show[key] = inner
    }
}
