import XCTest

extension StubControl {
    /// How the stub answers "Add steps" from now on: `ok`, `fail` (500), `slow` (held until `releaseStepLimit()`),
    /// `nolimit` (409), `limited` (429), `notfound` (404) or `unauthorized` (401).
    func setStepLimitMode(_ mode: String) throws { try post("context/mode", mode) }

    /// Lets the answer the stub holds in `slow` mode go.
    func releaseStepLimit() throws { try post("context/release", "go") }

    /// The running turn ends: the next page carries no turn.
    func endStepLimitTurn() throws { try post("context/end-turn", "go") }

    /// One line per "Add steps" request the stub took.
    func stepLimitRequests() throws -> [String] {
        try get("context/log").split(separator: "\n").map(String.init).filter { $0.hasPrefix("POST") }
    }

    /// How many held answers the stub has sent.
    func stepLimitAnswersSent() -> Int {
        (getIfPresent("context/log") ?? "").split(separator: "\n").filter { $0 == "answered" }.count
    }
}
