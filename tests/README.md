# How the tests work

A test is worth keeping when it fails because the behavior changed, and for no other reason. It must be fast, give the same result every time, and not depend on other tests. This page has the rules, the tools that measure them, and the procedure to rewrite an area.

## Rules

`tests/Unit/TestRulesTest.php` checks the first five rules in everything that is not listed as old. A new folder or file follows them from the start.

`tests/Harness/old/` has one text file for each area that is not rewritten yet. It lists the folders and loose files of that area, one path on each line. Never add a path. `operations.txt` stays: it holds the Ansible tests, which are not part of the rewrite.

1. **Time stands still.** Each test starts at `TEST_NOW`. Move the clock with `$this->travel()`, or with `freezeTestClock(now()->addHour())` in a unit test. Never read the real clock.
2. **Nothing sleeps.** `Sleep` is faked and moves the test clock.
3. **Nothing reaches the network.** A request without a fake answer fails the test. Do not swap the HTTP client for a new one: that removes the block.
4. **Unit tests have no app.** Starting the app costs 25 ms, a plain test 0.2 ms. Logic that takes values and returns values belongs in `tests/Unit`.
5. **One RSA key for each process.** Use `testRsaKey()`. A new key costs 150 ms.
6. **Test each behavior once, at the cheapest level that can fail for it.** One test may check every effect of one action. Use a dataset for cases that differ only in their values.
7. **Set up only what the behavior needs.** Put setup in a `beforeEach` only when every test of the file uses it. CI fails a test that uses more than 6 seconds of processor time; most need 0.01. CI can be 2.5 times slower than your machine, so stay below 2 seconds there.
8. **Check what a caller can see:** the returned value, the saved row, the request sent, the job queued. Do not check which internal method ran.
9. **Deny one value at a time.** `->not->toContain('a', 'b')` passes when only one of them is missing. `TestRulesTest` checks this too.

## Tools

Cost of each test, then reruns in random order, at year end, on a leap day, across a clock change and on a busy machine:

```bash
php tests/Harness/diagnose.php tests/Feature/CoOwner --json=/tmp/diagnose.json
```

Share of planted bugs that the tests catch (needs the `pcov` extension). `--sample` limits the number of bugs, and the choice is the same in each run:

```bash
php tests/Harness/mutate.php app/Services/CoOwner --tests=tests/Feature/CoOwner --json=/tmp/mutate.json
```

## Rewriting an area

1. **Measure** the old tests with both tools. Keep the JSON files.
2. **List** every behavior that the old tests check, one line each, with exact values and the negative checks. Give each line an ID.
3. **Replace.** Delete the old tests, delete the file of the area in `tests/Harness/old/`, and write new tests from the list. Do not change the code under test.
4. **Compare.** Every line of the list has a test. The mutation score is the same or higher, and no bug that the old tests caught is missed now without a reason. All reruns pass. The area is faster. If one of these fails, keep the old tests.
5. **Load everything once:** `./vendor/bin/pest tests/Unit/TestRulesTest.php tests/Unit/TestHelpersAreSharedTest.php`. Two test files with a function of the same name stop the whole suite.
6. **Review** by someone who did not write the new tests: list against tests, line by line.

When a rewrite shows a problem that can come back, fix the rule or the tool, not only the test.
