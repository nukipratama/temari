## Showing UI options and finished work

The owner compares UI options, and the before and after of a finished PR, side by side on one local page. Loose image files are hard to compare, and clips inside a PR description go unseen.

### 1. Make the options

- One self-contained HTML file per option: inline CSS and JS, no dev server, no network requests. It is a live copy of the page around the change, so folds, tabs and the states that matter respond to a tap.
- It reads `?ground=light|dark` (default light) and works at 390 and 1280 px wide.
- Demo data only: images end up in a public repository.
- Two or three options that really differ. Open each at both widths on both grounds before handing it over.
- Save them as `/tmp/temari-options/<issue>/A.html`, `B.html` and so on. They are thrown away after the pick and never committed.

A mockup only settles the look. The built page still gets real screenshots at every viewport on both grounds.

### 2. Put them on the page

Copy the template beside the files and describe them in `set.js`:

```bash
cp .claude/skills/browser-review/options/index.html /tmp/temari-options/<issue>/
```

```js
window.SET = {
    title: 'Season goal on Plan',
    options: [
        { key: 'A', name: 'one plain line', note: 'Quietest, but the other goals stay hidden.' },
        { key: 'B', name: 'a row that opens', tag: 'recommended', note: 'One goal, tap for all of them.' },
    ],
    views: [
        { name: 'phone', file: '{o}.html' },
        { name: 'desktop', file: '{o}.html', width: 1280, height: 800, wide: true },
    ],
};
```

- `{o}` becomes the option's key and `{g}` the ground. A file ending in `.html` shows as a live page and gets `?ground=`; anything else shows as an image that enlarges on a tap.
- `width` and `height` size a live page (default 390 by 844). `wide` puts the options below each other in a narrow pane. A view can carry its own `options`.
- Before and after of a finished PR: `options: [{ key: 'before', name: 'today' }, { key: 'after', name: 'this PR' }]` (every option needs a `name`), views such as `{ name: 'Plan', file: '{o}-plan-390-{g}.jpg' }`, and `clips: [{ name: 'opening a day', file: 'after-day-390-light.mp4' }]`.

### 3. Show it

`.claude/launch.json` is not in git, so a new worktree has none. Create it as `{ "version": "0.0.1", "configurations": [] }` if it is missing, and add this entry to `configurations` if it is not there:

```json
{
    "name": "options-preview",
    "runtimeExecutable": "python3",
    "runtimeArgs": ["-m", "http.server", "4849", "--bind", "127.0.0.1", "--directory", "/tmp/temari-options"],
    "port": 4849
}
```

Start it with `preview_start`, or skip that when another session already serves port 4849: it serves the same folder. Open `http://localhost:4849/<issue>/`, check it once with a screenshot, and bring the Browser pane forward. Then ask with `AskUserQuestion`, using the option keys, with the trade-off of each. When a UI PR is ready, show its before, after and clips this way before asking about the merge; they stay in the PR as well.

### Who does what

A subagent or child session never shows options or asks for the pick. It reports every absolute path with one line of reasoning per option and its recommendation; a child session sends that to its parent with SendMessage. The session the owner is talking to builds the page and asks.
