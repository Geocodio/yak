import AppKit
import Foundation
import Testing

@testable import QuickCore

@MainActor @Suite struct PasteboardContentTests {
    private func board() -> NSPasteboard {
        let board = NSPasteboard(name: NSPasteboard.Name("quick-test-\(UUID().uuidString)"))
        board.clearContents()
        return board
    }

    private func png() -> Data {
        let bitmap = NSBitmapImageRep(
            bitmapDataPlanes: nil, pixelsWide: 2, pixelsHigh: 2, bitsPerSample: 8, samplesPerPixel: 4,
            hasAlpha: true, isPlanar: false, colorSpaceName: .deviceRGB, bytesPerRow: 0, bitsPerPixel: 0)!
        return bitmap.representation(using: .png, properties: [:])!
    }

    @Test func fileAddressesWinOverTheirNames() throws {
        let board = board()
        let url = URL(fileURLWithPath: "/tmp/notes.txt")
        board.writeObjects([url as NSURL])
        board.setString("notes.txt", forType: .string)
        #expect(PasteboardContent.read(board) == .files([url]))
    }

    @Test func anImageWithoutTextIsAnImage() throws {
        let board = board()
        let data = png()
        board.setData(data, forType: .png)
        #expect(PasteboardContent.read(board) == .image(data))
        let tiffBoard = self.board()
        let tiff = try #require(NSImage(data: data)?.tiffRepresentation)
        tiffBoard.setData(tiff, forType: .tiff)
        #expect(PasteboardContent.read(tiffBoard) == .image(tiff))
    }

    @Test func textStaysText() {
        let board = board()
        board.setString("Fix the footer", forType: .string)
        #expect(PasteboardContent.read(board) == nil)
        board.setData(png(), forType: .png)
        #expect(PasteboardContent.read(board) == nil)
    }

    @Test func aDragIsJudgedByTypeAloneWithoutReadingAnything() {
        let files = board()
        files.writeObjects([URL(fileURLWithPath: "/tmp/a.txt") as NSURL])
        #expect(PasteboardContent.holdsFilesOrImage(files))
        let image = board()
        image.setData(Data("not an image at all".utf8), forType: .png)
        #expect(PasteboardContent.holdsFilesOrImage(image))
        let text = board()
        text.setString("words", forType: .string)
        #expect(!PasteboardContent.holdsFilesOrImage(text))
        text.setData(Data([1]), forType: .png)
        #expect(!PasteboardContent.holdsFilesOrImage(text))
    }

    @Test func aPasteTakesNoPromisedFilesButADropDoes() throws {
        final class Provider: NSObject, NSFilePromiseProviderDelegate {
            func filePromiseProvider(_ provider: NSFilePromiseProvider, fileNameForType fileType: String) -> String {
                "a.txt"
            }
            func filePromiseProvider(
                _ provider: NSFilePromiseProvider, writePromiseTo url: URL,
                completionHandler: @escaping (Error?) -> Void
            ) { completionHandler(nil) }
        }
        let delegate = Provider()
        let board = board()
        board.writeObjects([NSFilePromiseProvider(fileType: "public.plain-text", delegate: delegate)])
        board.setData(png(), forType: .png)
        if case .promises? = PasteboardContent.read(board) {} else { Issue.record("a drop reads the promise") }
        #expect(PasteboardContent.read(board, allowingPromises: false) == .image(png()))
    }
}
