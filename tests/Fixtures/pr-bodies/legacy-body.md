<!-- yak:walkthrough -->
### Video walkthrough

![walkthrough preview](https://yak.example.com/artifacts/public/01EXAMPLEPOSTER0000000000)

▶ [Watch the full walkthrough (1:28)](https://yak.example.com/artifacts/abc12345/walkthrough.mp4)

[0:12](https://yak.example.com/threads/abc12345?walkthrough=12) Orders page · [0:22](https://yak.example.com/threads/abc12345?walkthrough=22) Export button · [0:46](https://yak.example.com/threads/abc12345?walkthrough=46) Downloaded file
<!-- /yak:walkthrough -->

<!-- yak:screenshots -->
### Screenshots

![Orders page with the Export CSV button](https://yak.example.com/artifacts/abc12345/export-button.png)

_Orders page with the Export CSV button_

![Downloaded orders file open in a spreadsheet](https://yak.example.com/artifacts/abc12345/export-file.png)

_Downloaded orders file open in a spreadsheet_
<!-- /yak:screenshots -->

**Source:** linear
**Started by:** Jane Doe
**Responsible:** Jane Doe
**Task:** [LINEAR-PROJ-123](https://linear.app/acme/issue/PROJ-123/export-orders-as-csv)
**Yak thread:** [Export orders as CSV from the orders page](https://yak.example.com/threads/abc12345)
**Repository:** acme/web
**Attempts:** 4

---

<!-- yak:description -->
I've added an empty commit on this branch (`1a2b3c4d`) so CI runs again once the branch is pushed. Nothing else changed.

## Summary

The orders page now has an Export CSV button. It downloads the filtered orders with one row per order, so finance can open them in a spreadsheet without copying from the page. Names with accents, such as José, stay intact in the file.

- **Filters apply.** The file holds the orders the page shows, not every order.
- **One row per order.** Line items are joined into a single cell.
- **Large exports are capped.** Past 10,000 rows the button asks for a narrower filter.
- **Exports are not saved.** The file is built on request and nothing is stored.

## Changes

### Export
- **Builder** — `ReportAssembler` collects the filtered orders into an `ExportSource` with the columns the file needs: number, date, customer, total and status.
- **File format** — the new `ExportBuilder` class writes the rows as UTF-8 CSV with a header line and quotes every cell that contains a comma.
- **Storage** — a new `orders.notes` column holds the optional note shown in the file, never the customer's address.
- **Limits** — requests above 10,000 rows return a validation message instead of a file.

### Orders page
- **Button** — an Export CSV button sits next to the filters and keeps them when the file is requested.
- **Loading state** — the button shows a spinner while the file is prepared and is disabled until it finishes.
- **Layout** — the page header now wraps, so the button no longer overlaps the title on narrow screens.
- **Static analysis** — removed two unnecessary nullsafe accesses in `ReportAssembler` that Larastan flagged.

Visual capture: done (real flow)

🤖 Generated with [Claude Code](https://claude.com/claude-code)
<!-- /yak:description -->

<!-- yak:siblings -->
<!-- /yak:siblings -->
