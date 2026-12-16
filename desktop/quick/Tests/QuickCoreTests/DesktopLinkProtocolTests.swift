import Foundation
import Testing

@testable import QuickCore

@Suite struct DesktopLinkProtocolTests {
    private let installation = UUID(uuidString: "11111111-2222-3333-4444-555555555555")!

    private func parse(_ text: String) -> DesktopLinkParse { DesktopLinkRequest.parse(Data(text.utf8)) }

    private func object(_ data: Data) throws -> [String: Any] {
        try #require(JSONSerialization.jsonObject(with: data) as? [String: Any])
    }

    @Test func anInstallationsRequestParses() {
        #expect(parse(#"{"id":"a1","type":"installations"}"#) == .request(id: "a1", .installations))
    }

    @Test func aSessionCodeRequestParses() {
        let line =
            #"{"id":"a2","type":"sessionCode","installation":"\#(installation.uuidString)","path":"/threads/abc12345"}"#
        #expect(parse(line) == .request(id: "a2", .sessionCode(installation: installation, path: "/threads/abc12345")))
    }

    @Test func anOpenConnectRequestParses() {
        #expect(parse(#"{"id":"a3","type":"openConnect"}"#) == .request(id: "a3", .openConnect))
        #expect(parse(#"{"id":"1","type":"quit"}"#) == .request(id: "1", .quit))
    }

    @Test func anUnknownTypeAnswersAnError() throws {
        let result = parse(#"{"id":"a4","type":"deleteEverything"}"#)
        #expect(result == .failure(id: "a4", .unknownRequest))
        let answer = try object(DesktopLinkAnswer.error(id: "a4", .unknownRequest).line)
        #expect(answer["id"] as? String == "a4")
        #expect(answer["error"] as? String == "unknownRequest")
    }

    @Test(arguments: [
        "not json", "[]", "{}", #"{"type":"installations"}"#, #"{"id":7,"type":"installations"}"#,
        #"{"id":"a","type":"sessionCode"}"#, #"{"id":"a","type":"sessionCode","installation":"nope","path":"/"}"#,
        #"{"id":"a","type":"sessionCode","installation":"11111111-2222-3333-4444-555555555555","path":5}"#,
    ])
    func malformedInputIsAnError(line: String) {
        guard case .failure = parse(line) else {
            Issue.record("expected a failure")
            return
        }
    }

    @Test func aMalformedRequestKeepsItsIdWhenItHasOne() {
        #expect(parse(#"{"id":"a5","type":"sessionCode"}"#) == .failure(id: "a5", .badRequest))
        #expect(parse("not json") == .failure(id: nil, .badRequest))
    }

    @Test func aTooLongIdIsRefused() {
        let id = String(repeating: "x", count: 300)
        #expect(parse(#"{"id":"\#(id)","type":"installations"}"#) == .failure(id: nil, .badRequest))
    }

    @Test func theInstallationsAnswerHasTheWireShape() throws {
        let row = DesktopLinkInstallation(
            id: installation, name: "Acme", url: "https://yak.example.test", letter: "A", state: .ready,
            previewHostSuffix: nil)
        let answer = try object(
            DesktopLinkAnswer.installations(id: "a1", [row], defaultInstallation: installation).line)
        #expect(answer["id"] as? String == "a1")
        #expect(answer["defaultInstallation"] as? String == installation.uuidString)
        let rows = try #require(answer["installations"] as? [[String: Any]])
        #expect(rows.count == 1)
        #expect(rows[0]["id"] as? String == installation.uuidString)
        #expect(rows[0]["name"] as? String == "Acme")
        #expect(rows[0]["url"] as? String == "https://yak.example.test")
        #expect(rows[0]["letter"] as? String == "A")
        #expect(rows[0]["state"] as? String == "ready")
        #expect(rows[0]["previewHostSuffix"] is NSNull)
    }

    @Test func withNoDefaultTheAnswerHasANull() throws {
        let answer = try object(
            DesktopLinkAnswer.installations(id: "a1", [], defaultInstallation: nil, isStoreReadable: false).line)
        #expect(answer["isStoreReadable"] as? Bool == false)
        #expect(answer["defaultInstallation"] is NSNull)
    }

    @Test func everyStateHasItsWireWord() {
        #expect(
            DesktopLinkInstallation.State.allCases.map(\.rawValue) == ["ready", "signedOut", "unreachable", "tooOld"])
    }

    @Test func aCodeAnswerCarriesTheRedeemUrlAndTheCode() throws {
        let answer = try object(
            DesktopLinkAnswer.sessionCode(id: "a2", redeemUrl: "https://yak.example.test/desktop/redeem", code: "c0de")
                .line)
        #expect(answer["redeemUrl"] as? String == "https://yak.example.test/desktop/redeem")
        #expect(answer["code"] as? String == "c0de")
        #expect(answer["error"] == nil)
    }

    @Test func anOpenConnectAnswerIsOk() throws {
        let answer = try object(DesktopLinkAnswer.ok(id: "a3").line)
        #expect(answer["ok"] as? Bool == true)
    }

    @Test func anAnswerIsOneLineEndingInANewline() {
        let line = DesktopLinkAnswer.ok(id: "a3").line
        #expect(line.last == UInt8(ascii: "\n"))
        #expect(line.dropLast().contains(UInt8(ascii: "\n")) == false)
    }

    @Test func theChangeNoticeHasNoId() throws {
        let notice = try object(DesktopLinkAnswer.installationsChanged.line)
        #expect(notice["type"] as? String == "installationsChanged")
        #expect(notice["id"] == nil)
    }

    @Test func linesSplitOnNewlinesAcrossChunks() {
        var reader = DesktopLinkLineReader()
        #expect(reader.append(Data("{\"a\":1}\n{\"b\"".utf8)) == [.line(Data("{\"a\":1}".utf8))])
        #expect(reader.append(Data(":2}\n\n".utf8)) == [.line(Data("{\"b\":2}".utf8))])
    }

    @Test func aLineOver64KiBIsRefused() {
        var reader = DesktopLinkLineReader()
        let limit = DesktopLinkLimits.maxLineBytes
        #expect(reader.append(Data(repeating: 0x61, count: limit)) == [])
        #expect(reader.append(Data([0x61])) == [.tooLong])
        #expect(reader.isClosed)
        #expect(reader.append(Data("{}\n".utf8)) == [])
    }

    @Test func aLineOver64KiBInOneChunkWithItsNewlineIsRefused() {
        var reader = DesktopLinkLineReader()
        var chunk = Data(repeating: 0x61, count: DesktopLinkLimits.maxLineBytes + 1)
        chunk.append(UInt8(ascii: "\n"))
        #expect(reader.append(chunk) == [.tooLong])
    }

    @Test func aLineOfExactly64KiBIsAccepted() {
        var reader = DesktopLinkLineReader()
        var chunk = Data(repeating: 0x61, count: DesktopLinkLimits.maxLineBytes)
        chunk.append(UInt8(ascii: "\n"))
        #expect(reader.append(chunk) == [.line(Data(repeating: 0x61, count: DesktopLinkLimits.maxLineBytes))])
    }

    @Test func theOpenAddressPercentEncodesThePath() throws {
        let url = try #require(DesktopLinkURL.open(installation: installation, path: "/threads/a b?x=1&y=2+3#z"))
        #expect(
            url.absoluteString
                == "yak-desktop://open?installation=\(installation.uuidString)&path=%2Fthreads%2Fa%20b%3Fx%3D1%26y%3D2%2B3%23z"
        )
    }
}
