/// A thread that already works on a pull request or branch.
public struct ExistingWorkThread: Codable, Equatable, Sendable {
    public struct Owner: Codable, Equatable, Sendable {
        public let name: String
        public let firstName: String
    }

    public let id: String
    /// False for a teammate's private thread: its title and its activity stay hidden.
    public let isVisible: Bool
    public let title: String?
    public let lastActiveAt: String?
    public let owner: Owner?
    /// "none", "pending" or "declined".
    public let request: String
}

public struct OpenPullRequest: Codable, Equatable, Sendable {
    public let repo: String
    public let number: Int
    public let title: String
    public let url: String
    public let branch: String
    public let isDraft: Bool
    public let isMine: Bool
    public let isFork: Bool
    public let author: String?
    public let failedChecks: Int
    public let thread: ExistingWorkThread?
}

public struct OpenBranch: Codable, Equatable, Sendable {
    public let name: String
    public let thread: ExistingWorkThread?
}

public struct OpenWorkList: Codable, Equatable, Sendable {
    public let defaultBranch: String
    public let pullRequests: [OpenPullRequest]
    public let branches: [OpenBranch]
    public let hasMore: Bool
}

/// The work a new thread continues, as picked on the start form.
public struct ContinuedWork: Codable, Equatable, Sendable {
    public let pullRequest: Int?
    public let branch: String
    public let title: String?

    public init(pullRequest: Int?, branch: String, title: String?) {
        self.pullRequest = pullRequest
        self.branch = branch
        self.title = title
    }
}
