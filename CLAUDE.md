# Botfarm: working agreements

The plan is [`doc/PLAN.md`](doc/PLAN.md); the contracts are [`doc/PROTOCOL.md`](doc/PROTOCOL.md)
(§4 of the plan). Work goes one commit per row of PLAN.md §12. Before writing code, read PLAN.md
§0–§4, your block's section, your row in §12 and every file it lists under "Read before".

1. **Pavel commits. Never `git commit` or `git push`.** Stage with `git add`, and add every new
   file in the same turn that creates it. Finish by saying what changed, what is staged, and what
   Pavel should check by hand.
2. **Never `git stash` on a dirty tree.** For a baseline, use `git show HEAD:<file>`.
3. **Tests come with the commit.** Every commit adds PHPUnit tests for what it builds, and runs
   `composer test` and `composer phpstan` until they are green. The "Done when" column of §12 is
   the acceptance check. Say which parts you could not check yourself (a WSL-only path, a second
   computer).
   **Coverage: close to 100 %.** Pavel wants almost full line coverage of `server/src`,
   `agent/src`, `common/src` and `packages/bot-kit/src`. Check it with `composer coverage`
   before finishing. An uncovered line is a missing test, unless it can't run in a unit test (it
   starts a real process, needs a real MySQL, or probes WSL or Windows). Keep such code thin, behind
   an interface the tests fake, and list what stays uncovered, and why, in the summary.
4. **Instrument, don't guess.** When something behaves unexpectedly on a real client, add a log
   line or a probe and look. Don't reason it out. (PLAN.md §1 is what guessing cost: the first two
   diagnoses of the freeze were wrong.)
5. **Never `error_log()`.** Log through `Botfarm\Common\Log`.
6. **Port, don't reinvent.** Several pieces exist already in the game repos, debugged the hard way
   (SSH quirks, WSL keep-alive, MySQL in RAM, the GC fix). Each section of the plan says what to
   port from where. Read the original and keep its comments' reasons in the new code.
7. **The contracts in §4 are fixed.** If a commit needs a contract changed (an endpoint, a table,
   a manifest key), change §4 of PLAN.md and `doc/PROTOCOL.md` in the same commit and say so in
   the summary.
8. **Questions.** If something in your row is unclear or contradicts the code, stop and ask Pavel.
   Don't pick silently.
9. When you finish a row, update the "Current position" line at the top of PLAN.md.
