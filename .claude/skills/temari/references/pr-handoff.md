## PR handoff

Every pull request is a reviewer handoff, not just a change list. Its body is [.github/pull_request_template.md](../../../../.github/pull_request_template.md), filled in: GitHub does not apply the template to a body sent with `--body-file`, so copy the file to start the draft. Keep the headings and their order, never add a new top-level heading, and delete the sections and comments that don't apply. PRs opened by bots are exempt.

**In the open**, about 200 words in plain language, with no file names or commands:

- **Warning line:** only when the PR changes stored data, raises LLM cost, touches security, or can't be undone with a plain revert. For security, follow the rule on security fixes below.
- **What changes** (always): the outcome in one or two sentences, with a before/now table when that is clearer. A UI change shows the phone before/after image on light and on dark; one with motion or interaction (transitions, popovers, gestures, loading states) also shows a short real-speed before/after clip on both grounds, recorded per the `browser-review` skill's clips recipe.
- **You need to do:** only when the owner has a step to take, each marked before or after merging.
- **Needs your eye** (always): each decision the agent made and each departure from the issue, numbered, with its reason; "Nothing." when there are none.
- **Checked** (always): one row per check with its result. What was not checked, or was checked before a later change, is said here, with unchecked items last and in bold.

**In the folds** (`<details>`, with a blank line after `<summary>` so the markdown renders):

- **Commands for each step:** the exact commands behind "You need to do".
- **More screenshots:** desktop and the other sizes, with the matrix of touched surfaces verified on both grounds, a ≥1280px viewport included.
- **Files and how it works:** the settled decision or acceptance criteria the PR implements, the affected files and subsystems, including migrations, jobs, queues, backfills and external-service effects, and the exact verification commands.
- **How to try it:** fixtures, flags, routes or focused tests that reproduce the behavior.
- **Risk and undo:** rollout, privacy, failure, rollback and follow-up notes, including demo-data exclusions where relevant.

`gh pr edit <n> --attach '<file>#<alt>'` uploads screenshots without a browser; it appends them at the end unless the body already references the file's path, so reference each one where it belongs. Give a video no `#<alt>`: it fails the whole upload.

Use `Closes #<n>` in the PR body (a lower [stack](stacked-prs.md) layer sharing one issue says `Part of #<n>`), keep issue/PR text free of secrets and identifying athlete data, and update the same sections when later pushes change scope or verification. The repository is public: describe athlete ids, emails, hostnames and per-athlete costs rather than pasting them.

**Security fixes.** Public issues, PRs, commits and code comments describe a security fix by what it changes. They never say that production is currently exposed, or until which version, and never weigh a mitigation's gaps. Exposure windows and mitigation trade-offs go in a draft security advisory.

**Drafting.** Copy the template to `.planning/pr-<n>.md`, fill it in there, change it with Edit, and send it with `gh pr create|edit --body-file`; never patch a body in place with perl or sed. After an upload, copy the live body (`gh pr view <n> --json body -q .body`) back into the draft before the next edit, or the uploaded links are lost.

**CI.** A check blocks merging only when its job is in `ci.yml` under `ci-gate`'s `needs`, directly or inside a reusable workflow such a job calls; a standalone workflow is advisory.

**Merging.** Merge with `gh pr merge <n> --squash --match-head-commit <sha>`, where `<sha>` is the full head SHA that was reviewed (`gh pr view <n> --json headRefOid -q .headRefOid` at review time): the flag rejects a short SHA, and looking the head up at merge time would merge a commit pushed after review. Never run `gh pr merge --delete-branch` while another worktree has the PR's branch checked out: gh then runs `git worktree remove` on that worktree, which can stop partway and leave it half deleted. Remove the worktree with `scripts/worktree remove <path>` first, or merge without the flag and delete the branch afterwards.
