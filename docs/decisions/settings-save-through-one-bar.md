---
title: Settings save through one bar
description: Settings is three cards of rows that state what is saved and open in place, and every setting waits in one save bar instead of some saving at once and others on their own button.
tags: [decision, design, settings]
status: accepted
reviewed: 2026-12-24
code_refs:
  - resources/js/pages/Settings/Index.tsx
  - resources/js/pages/Settings/useSettingsDraft.ts
  - resources/js/lib/settingsDraft.ts
  - resources/js/components/settings/SaveBar.tsx
  - resources/js/components/settings/SettingsGroupRow.tsx
  - resources/js/hooks/useLeaveGuard.ts
---

# Settings save through one bar

## Context

Settings was one form almost four phone screens long. Switches and the theme saved on the tap, while training days and heart-rate zones each had their own save button. A switch that failed to save stayed flipped and said nothing.

## Decision

The owner picked the layout from three rendered options and the way to save from two, on both grounds.

- **Three cards of rows.** "your running", "the app" and "you" hold rows that say what is saved now and open in place, so every setting is at most two taps from the top.
- **Every setting waits for save.** One bar counts the changes, says whether they rebuild the plan, and offers undo and save. Light or dark waits too.
- **A failed save keeps the changes** and offers "try again".
- **Leaving with unsaved changes asks first**, on every way out of the page.
- **Fewer runs a week keeps the picked days** and asks for some to be taken away, instead of clearing them.
- **Taking the long run day away asks for a new one**, because the plan ignores picked days without it.
- **Actions keep their own buttons:** connecting, disconnecting, resetting zones, the test notification, logging out and deleting the account.

## Rejected

- **Every change saves itself, with undo.** One tap fewer for a switch, but a stray tap could rebuild the plan before it was undone.
- **One card per group.** The least new code, but seven equal cards with nothing grouping them.
- **A sheet or side panel per group.** The best use of a desktop screen, but two behaviours to keep working and number fields sharing a small sheet with the phone keyboard.

## Consequences

- A single switch takes one more tap than before.
- Groups save through their existing endpoints one after another, so a refusal can leave some saved and some not. The bar then counts only what is left.
