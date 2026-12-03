# Release 1.4.1: docs/context/ is no longer tracked

Date: 2026-12-04 01:41 +0300. Agent: claude.

- **What changed:** VERSION, each SKILL.md version line and CHANGELOG.md say 1.4.1. The release removes docs/context/ from the repository; .gitignore keeps it out. No skill content changed.
- **The command:** `bin/check-update.sh`
- **When to run it:** After you copy the skills: it reports one line when a newer release exists.
- **What it must never do:** Never track docs/context/ again: it holds working notes, not package documentation.
