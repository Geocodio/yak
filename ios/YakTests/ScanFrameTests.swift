import CoreGraphics
import Testing

@testable import Yak

@Suite struct ScanFrameTests {
    @Test func theFrameClosesAroundATurnedCode() {
        let corners = [
            CGPoint(x: 100, y: 210), CGPoint(x: 190, y: 200), CGPoint(x: 110, y: 300), CGPoint(x: 200, y: 290),
        ]
        let frame = ScanFrame.around(corners)
        #expect(frame.midX == 150 && frame.midY == 250)
        #expect(frame.width == 120 && frame.height == 120)
        #expect(corners.allSatisfy { frame.contains($0) })
    }

    @Test func noCornersGiveNoFrame() { #expect(ScanFrame.around([]) == .zero) }
}
