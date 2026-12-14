import AppKit
import Testing

@testable import QuickCore

struct PanelPlacementTests {
    private let size = CGSize(width: 810, height: 216)
    private let screen = CGRect(x: 0, y: 0, width: 1600, height: 1000)

    @Test func theCardIsCenteredAQuarterFromTheTop() {
        let frame = PanelPlacement.frame(size: size, cardTopInset: 28, in: screen)
        #expect(frame.midX == 800)
        // The card's top edge is 250 points below the top of the screen.
        #expect(frame.maxY - 28 == 750)
        #expect(frame.size == size)
    }

    @Test func theMenuBarAndDockAreRespected() {
        let visible = CGRect(x: 0, y: 70, width: 1600, height: 900)
        let frame = PanelPlacement.frame(size: size, cardTopInset: 28, in: visible)
        let expectedTop: CGFloat = 745
        #expect(frame.maxY - 28 == expectedTop)
        #expect(visible.contains(frame))
    }

    @Test func aSecondDisplayAtANegativeOriginIsUsedWhereItIs() {
        let visible = CGRect(x: -1920, y: 200, width: 1920, height: 1080)
        let frame = PanelPlacement.frame(size: size, cardTopInset: 28, in: visible)
        #expect(frame.midX == -960)
        #expect(visible.contains(frame))
    }

    @Test func aSmallDisplayKeepsTheWindowInside() {
        let visible = CGRect(x: 0, y: 0, width: 700, height: 200)
        let frame = PanelPlacement.frame(size: size, cardTopInset: 28, in: visible)
        #expect(frame.minX == 0)
        #expect(frame.maxY == 200)
    }

    @Test func theDisplayWithThePointerIsPicked() {
        let left = PanelPlacement.Display(
            frame: CGRect(x: -1920, y: 0, width: 1920, height: 1080),
            visibleFrame: CGRect(x: -1920, y: 0, width: 1920, height: 1050))
        let main = PanelPlacement.Display(
            frame: CGRect(x: 0, y: 0, width: 1600, height: 1000),
            visibleFrame: CGRect(x: 0, y: 0, width: 1600, height: 975))
        #expect(PanelPlacement.visibleFrame(containing: CGPoint(x: -5, y: 500), in: [main, left]) == left.visibleFrame)
        #expect(PanelPlacement.visibleFrame(containing: CGPoint(x: 5, y: 500), in: [main, left]) == main.visibleFrame)
        #expect(
            PanelPlacement.visibleFrame(containing: CGPoint(x: 9000, y: 9000), in: [main, left]) == main.visibleFrame)
        #expect(PanelPlacement.visibleFrame(containing: .zero, in: []) == nil)
    }

    @Test func aNewHeightKeepsTheTopEdge() {
        let frame = CGRect(x: 100, y: 500, width: 810, height: 216)
        let taller = PanelPlacement.resized(frame, toHeight: 486, in: screen)
        #expect(taller.maxY == frame.maxY)
        #expect(taller.minX == frame.minX)
        #expect(taller.height == 486)
    }

    @Test func aNewHeightThatWouldLeaveTheScreenMovesUpJustEnough() {
        let frame = CGRect(x: 100, y: 100, width: 810, height: 216)
        let taller = PanelPlacement.resized(frame, toHeight: 486, in: screen)
        #expect(taller.minY == 0)
        #expect(taller.height == 486)
    }
}
