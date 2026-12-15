import Foundation
import Testing

@testable import YakKit

@Test func theOpenWorkListDecodes() throws {
    let json = """
        {"defaultBranch":"main","hasMore":true,
         "pullRequests":[{"repo":"example/web","number":412,"title":"New hero","url":"https://github.test/412",
           "branch":"try-new-hero","isDraft":false,"isMine":true,"isFork":false,"author":null,"failedChecks":2,
           "thread":{"id":"abc","isVisible":false,"title":null,"lastActiveAt":null,
             "owner":{"name":"Person Example","firstName":"Person"},"request":"pending"}}],
         "branches":[{"name":"topic","thread":null}]}
        """
    let list = try JSONDecoder().decode(OpenWorkList.self, from: Data(json.utf8))
    #expect(list.defaultBranch == "main" && list.hasMore)
    #expect(list.pullRequests[0].number == 412 && list.pullRequests[0].failedChecks == 2)
    #expect(list.pullRequests[0].thread?.isVisible == false && list.pullRequests[0].thread?.request == "pending")
    #expect(list.branches == [OpenBranch(name: "topic", thread: nil)])
}
