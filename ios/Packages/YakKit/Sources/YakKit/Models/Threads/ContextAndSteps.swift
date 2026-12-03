import Foundation

/// What the thread's session holds, as of its latest assistant message.
public struct ContextUsage: Codable, Equatable, Sendable {
    public let tokens: Int
    public let input: Int
    public let cacheRead: Int
    public let cacheCreation: Int

    public init(tokens: Int, input: Int = 0, cacheRead: Int = 0, cacheCreation: Int = 0) {
        self.tokens = tokens
        self.input = input
        self.cacheRead = cacheRead
        self.cacheCreation = cacheCreation
    }

    private enum CodingKeys: String, CodingKey { case tokens, input, cacheRead, cacheCreation }

    public init(from decoder: any Decoder) throws {
        let container = try decoder.container(keyedBy: CodingKeys.self)
        tokens = try container.decode(Int.self, forKey: .tokens)
        input = try container.decodeIfPresent(Int.self, forKey: .input) ?? 0
        cacheRead = try container.decodeIfPresent(Int.self, forKey: .cacheRead) ?? 0
        cacheCreation = try container.decodeIfPresent(Int.self, forKey: .cacheCreation) ?? 0
    }
}

/// The running turn's steps so far and its step limit. A turn a person started has no limit, so `canAddSteps` is false.
public struct ComposerTurn: Codable, Equatable, Sendable {
    public let steps: Int
    public let limit: Int?
    public let canAddSteps: Bool
    /// How many steps "Add steps" adds; the server decides.
    public let stepsToAdd: Int

    public init(steps: Int, limit: Int? = nil, canAddSteps: Bool = false, stepsToAdd: Int = 0) {
        self.steps = steps
        self.limit = limit
        self.canAddSteps = canAddSteps
        self.stepsToAdd = stepsToAdd
    }

    private enum CodingKeys: String, CodingKey { case steps, limit, canAddSteps, stepsToAdd }

    public init(from decoder: any Decoder) throws {
        let container = try decoder.container(keyedBy: CodingKeys.self)
        steps = try container.decode(Int.self, forKey: .steps)
        limit = try container.decodeIfPresent(Int.self, forKey: .limit)
        canAddSteps = try container.decodeIfPresent(Bool.self, forKey: .canAddSteps) ?? false
        stepsToAdd = try container.decodeIfPresent(Int.self, forKey: .stepsToAdd) ?? 0
    }
}

/// The answer to "Add steps": `status` is `raised`, `added` how many steps it added, and `turn` the numbers now.
public struct StepLimitAnswer: Decodable, Equatable, Sendable {
    public let status: String
    public let added: Int
    public let turn: ComposerTurn?

    private enum CodingKeys: String, CodingKey { case status, added, turn }

    public init(from decoder: any Decoder) throws {
        let container = try decoder.container(keyedBy: CodingKeys.self)
        status = try container.decode(String.self, forKey: .status)
        added = try container.decodeIfPresent(Int.self, forKey: .added) ?? 0
        turn = (try? container.decodeIfPresent(ComposerTurn.self, forKey: .turn)) ?? nil
    }
}

/// How "Add steps" ended: the outcome, and on success the numbers the server says hold now.
public struct StepLimitResult: Equatable, Sendable {
    public let outcome: ThreadActionOutcome
    public let turn: ComposerTurn?
    /// How many steps the answer says it added; 0 without a success.
    public let added: Int

    public init(outcome: ThreadActionOutcome, turn: ComposerTurn? = nil, added: Int = 0) {
        self.outcome = outcome
        self.turn = turn
        self.added = added
    }
}

/// One pull request of the thread, in the web's merge order. `state` is open, merged or closed (a newer server may add
/// draft); `checks` is passing, failing, pending or nil when no checks were seen. Both stay strings so a value this
/// build does not know decodes.
public struct ShownPullRequest: Codable, Equatable, Sendable {
    public let number: Int
    public let url: String
    public let repository: String
    public let state: String
    public let checks: String?

    public init(number: Int, url: String, repository: String = "", state: String = "open", checks: String? = nil) {
        self.number = number
        self.url = url
        self.repository = repository
        self.state = state
        self.checks = checks
    }

    private enum CodingKeys: String, CodingKey { case number, url, repository, state, checks }

    public init(from decoder: any Decoder) throws {
        let container = try decoder.container(keyedBy: CodingKeys.self)
        number = try container.decode(Int.self, forKey: .number)
        url = try container.decode(String.self, forKey: .url)
        repository = try container.decodeIfPresent(String.self, forKey: .repository) ?? ""
        state = try container.decodeIfPresent(String.self, forKey: .state) ?? ""
        checks = try container.decodeIfPresent(String.self, forKey: .checks)
    }
}
