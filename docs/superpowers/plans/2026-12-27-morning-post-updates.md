# Automatic Morning Post Updates Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Automatically keep each morning DTEK post consistent with changes to its configured group's daily plan.

**Architecture:** Persist message identity and a semantic daily-plan fingerprint in the existing delivery receipt. A new sync action refreshes source data and edits changed posts under the existing per-day lock; edits retry idempotently without creating replacement posts.

**Tech Stack:** PHP 8.3+, cURL, existing Composer autoload and private JSON runtime state.

**Spec:** docs/superpowers/specs/2026-12-27-morning-post-updates-design.md

## Global Constraints

- Preserve initial-send duplicate protection and fresh, fully published plan requirements.
- Keep refresh/status free of Telegram delivery effects; introduce sync for automatic edits.
- Use Hestia native CLI, scope changes to Lightbot, and preserve existing runtime data.
- No new dependencies or database migration.

## Review Focus

- Interrupted edits retry the same message; interrupted initial sends never resend.
- Changed bot/chat configuration cannot redirect an old receipt's edit.
- Expired or unpublished plans cannot overwrite a valid post.
- Heartbeat, random copy and tomorrow-only changes cannot cause repeated edits.
- Legacy receipts and deleted messages cannot create replacement posts.

## Task 1: Telegram edit transport

Files: src/Hobotix/Lightbot/TelegramClient.php; tests/telegram.php.

Interface: edit(string token, string chat, int messageId, array message, string format = 'rich'): array, returning the existing delivery status shape plus actual format.

- [x] Add failing tests for rich/basic editing, preserved inline controls, same-message fallback, not-modified success, uncertain results, definite rejection and invalid targets.
- [x] Implement editMessageText transport; fallback only on definite unsupported-rich rejection; never use a send method for edits.
- [x] Run php tests/telegram.php and commit the transport/tests.

## Task 2: Persisted daily reconciliation

Files: src/Hobotix/Lightbot/MorningDigest.php; src/Hobotix/Lightbot/MessageComposer.php; tests/updates.php; tests/run.php.

Interfaces: MorningDigest::update(array domains, DateTimeImmutable now): array reads cached schedules only. Existing run saves message_id, format, target and plan_hash after initial delivery.

- [x] Add failing tests: after-noon plan change edits the original ID; unchanged, heartbeat and tomorrow-only changes skip; unavailable morning recovers; stale/unpublished plans skip; midnight/date, locks, target changes and corrupt/legacy receipts fail closed; uncertain/interrupted edits retry without sending; retry_after and domain isolation hold.
- [x] Implement semantic day hashing, persistent edit intent/results and bounded backoff; keep a deterministic daily opener.
- [x] Run php tests/updates.php and the full suite, then commit.

## Task 3: Scheduling and deployment

Files: schedule.php; docs/operations.md.

- [x] Add sync to refresh caches then call update with the current Kyiv time; retain refresh/status behavior and structured outcomes.
- [x] Verify the sync entry point with isolated configuration and fake HTTP boundaries; run the full suite and PHP lint.
- [x] Request one whole-branch review and resolve blocking findings with regression tests.
- [x] Publish the reviewed commit to origin/master and deploy by pinned fast-forward from 713bcc4eda50aa50451a2dfc92b1d3404c7db4c6.
- [x] Back up/adopt today's verified morning IDs, preserving receipts and locks. Back up Hestia metadata and change only job 4 from refresh to sync.
- [x] Run sync, verify both edits and unchanged suppression, production tests/health, effective cron and worker reload. Update project memory and report release/checks.

## Execution notes

- Transport regression failed before edit() existed, then passed with same-message rich/basic editing. Daily reconciliation failed before message IDs were saved, then passed through the real cache/composer/client with only HTTP replaced.
- Ruling: keep refresh read-only with respect to Telegram and introduce sync instead of changing refresh side effects; this preserves existing operational inspection workflows.
- CLI sync failed with exit 2 before registration, then succeeded with isolated runtime/configuration and real public source reads, with Telegram disabled. HTTP failure/retry behavior is covered at the client boundary in isolated tests.
- The full suite currently passes 89 tests, including interrupted receipt persistence and a plan reverting after an uncertain edit.
- Review found that a later rejected edit could erase uncertainty about an earlier applied edit. A regression reproduced uncertain B, rejected C, then incorrectly skipped reverted A; preserve remote uncertainty until a confirmed successful edit.
- Ruling: Hobotix's basic-group user-history ID cannot be adopted directly. A read-only bot-owned lookup verified message 4282 against its exact timestamp, sender and group; the supergroup ID 235 for Charmpole is portable. Both existing posts can be adopted without sending replacements.

## Deployment evidence

- Feature commit 57fc4770980ca0391d14307efc1a4cd3ea71e3bf deployed on 2026-12-27; all 89 isolated tests passed on production PHP 8.4.29.
- Telegram accepted rich edits of the original Hobotix 4282 and Charmpole 235 morning posts at 12:49:56 Europe/Kyiv. Both receipts retain their original 09:00 delivery time and match the current verified daily plans.
- An immediate second sync returned unchanged for both domains. Hestia job 4 and the effective crontab use sync every five minutes; every other cron definition was preserved.
- Both callback workers reloaded. Production identity, published commit, tracked content, clean worktree, PHP runtime and read-only database checks passed.
