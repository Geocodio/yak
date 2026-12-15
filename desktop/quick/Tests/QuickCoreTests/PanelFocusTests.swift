import Testing

@testable import QuickCore

struct PanelFocusTests {
    @Test func theOrderIsTheReadingOrderAndSkipsWhatIsNotThere() {
        let available: Set<PanelFocus> = [.text, .notice, .mode, .repository, .start]
        var order: [PanelFocus] = [.text]
        for _ in 0..<4 { order.append(PanelFocus.next(after: order.last!, available: available, backwards: false)) }
        #expect(order == [.text, .notice, .mode, .repository, .start])
    }

    @Test func itWrapsAtBothEnds() {
        let available: Set<PanelFocus> = [.text, .attach, .start]
        #expect(PanelFocus.next(after: .start, available: available, backwards: false) == .text)
        #expect(PanelFocus.next(after: .text, available: available, backwards: true) == .start)
    }

    @Test func aControlThatVanishedStillHasANextOne() {
        #expect(PanelFocus.next(after: .model, available: [.text, .start], backwards: false) == .start)
        #expect(PanelFocus.next(after: .model, available: [.text, .start], backwards: true) == .text)
    }
}
