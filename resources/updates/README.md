# What's new — the office's own news

Every `.json` file here is one item on the **What's new** page (`/updates`), shown to
everyone signed in to the office. **Whoever changes the office writes an entry in the
same commit** — skip it only for a change nobody can notice (a refactor, a test).

## One file per change

Name: `YYYY-MM-DD-short-name.json` (the date the change ships; lowercase letters, digits, dashes).

```json
{
    "area": "it-board",
    "title": "Short headline",
    "points": ["What changed, in one plain sentence.", "A second point if needed."],
    "details": ["How it was before and what was wrong.", "What it does now and why."],
    "guide": ["Open the IT board.", "Press ... on a request.", "Press ..."],
    "images": [
        { "before": "card-before.png", "after": "card-after.png", "caption": "A request on the IT board." }
    ]
}
```

- `area`: one of `office`, `agents`, `it-board`, `website-plan`, `reports`, `facts`, `settings`
  (`App\Office\Updates\UpdateLog::AREAS`).
- `offices` (optional): the offices the news is for, for example `["kaleem"]`. Leave it out
  when the change reaches every office; name the office when it is only about one (a new agent
  in Kaleem's office is not news for Wanaan's).
- `points` is the summary on the list. `details`, `guide` and `images` are the full story.
- **`details` and `guide` are required** on entries dated 3 December 2026 or later.
- Pictures go in `images/<file name without .json>/`, named with lowercase letters, digits and
  dashes (`.png`, `.jpg`, `.webp`), under about 400 KB. Show made-up data only. They are
  served only to signed-in people and only when an entry names them.
- Write for the person using the office: what they will see or do differently. No class,
  file or test names, no keys, passwords or amounts.

`tests/Feature/UpdatesPageTest.php` reads every file here, so a broken entry fails CI
instead of reaching the site.
