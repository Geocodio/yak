import Testing

@testable import QuickCore

@Suite struct PeerRequirementTests {
    @Test func theRequirementNamesTheTeamAndTheShellIdentifier() {
        let text = PeerRequirement.string(teamIdentifier: "ABCDE12345", shellBundleIdentifier: "test.example.shell")
        #expect(
            text
                == #"anchor apple generic and certificate leaf[subject.OU] = "ABCDE12345" and identifier "test.example.shell""#
        )
    }

    @Test func onlyPlainIdentifiersAreWellFormed() {
        #expect(PeerRequirement.isWellFormed(teamIdentifier: "ABCDE12345", shellBundleIdentifier: "test.example.shell"))
        #expect(!PeerRequirement.isWellFormed(teamIdentifier: "", shellBundleIdentifier: "test.example.shell"))
        #expect(!PeerRequirement.isWellFormed(teamIdentifier: "ABCDE12345", shellBundleIdentifier: ""))
        #expect(!PeerRequirement.isWellFormed(teamIdentifier: "ABC\" or anchor apple", shellBundleIdentifier: "a.b"))
        #expect(!PeerRequirement.isWellFormed(teamIdentifier: "ABCDE12345", shellBundleIdentifier: "a.b\" or \"c"))
        #expect(!PeerRequirement.isWellFormed(teamIdentifier: "$(YAK_TEAM_ID)", shellBundleIdentifier: "a.b"))
    }
}
