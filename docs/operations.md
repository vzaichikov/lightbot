# DTEK schedules and Telegram alerts

LightBot requires PHP 8.3+, cURL, PDO MySQL and the existing Composer autoloader. No new Composer packages are required. The three-check monitor requires the database migration below. Scheduled commands are CLI-only. The dashboard remains read-only.

## Configuration

Keep credentials in ignored `config.php`. Per-domain additions are shown in `config.example.php`: `label`, and `dtek.region`, `dtek.group`, `dtek.address`. Kyiv city and Kyiv Oblast are different feeds. Charmpole's GPV14.1 mapping uses Берестейський 56А by the owner's explicit instruction; it does not independently establish the supply serving plain 56.

`runtime_dir` (or `LIGHTBOT_RUNTIME_DIR`) selects private writable storage. The default is `.lightbot-runtime` in the parent of the checkout. Production uses `/home/hobotix/web/light.hobotix.dev/.lightbot-runtime`, owned by hobotix, mode 0700. Keep it outside the webroot and out of Git. Cache, lock, digest and manual-verification records are mode 0600. Delivery records must be preserved across deployments; deleting them can permit repeat sends.

## HestiaCP scheduling

Use Hestia's CLI as an administrator. Do not edit the user's crontab directly: Hestia owns its metadata and rebuilds the effective crontab. Inspect existing entries before adding anything:

```sh
sudo /usr/local/hestia/bin/v-list-cron-jobs hobotix json
timedatectl show --property=Timezone --value
```

The production server timezone was verified as Europe/Kyiv. Preserve the existing minute monitoring entry and every unrelated/suspended entry. Add these only if absent:

```sh
sudo /usr/local/hestia/bin/v-add-cron-job hobotix '*/5' '*' '*' '*' '*' 'php /home/hobotix/web/light.hobotix.dev/public_html/schedule.php sync'
sudo /usr/local/hestia/bin/v-add-cron-job hobotix '*/5' '9-11' '*' '*' '*' 'php /home/hobotix/web/light.hobotix.dev/public_html/schedule.php morning'
```

The digest starts at **09:00 Europe/Kyiv**. The 09:00–11:55 window allows catch-up after downtime and up to three definite-rejection attempts, respecting Telegram retry_after. The worker also gates by Kyiv time internally. If the server timezone changes, update Hestia hours to match or run the worker every five minutes all day and retain its internal gate. Install no recurring tasks on development or Windows.

`run.php` holds a nonblocking lock across probing and confirming transitions. Event messages read the existing cache only; DTEK fetches cannot delay monitoring. The sync job fetches each configured region/group with bounded HTTPS requests, then reconciles today's tracked morning posts. The morning worker refreshes before its initial digest.

For an existing installation, replace only the matching refresh job through Hestia. Production uses job 4; inspect its current definition and back up Hestia metadata first:

```sh
sudo /usr/local/hestia/bin/v-change-cron-job hobotix 4 '*/5' '*' '*' '*' '*' 'php /home/hobotix/web/light.hobotix.dev/public_html/schedule.php sync'
```

The sync worker edits the original morning post when that group's current-day outage or possible-outage intervals change. It runs after 09:00 until Kyiv midnight and can replace an initially unavailable digest once a fresh, complete daily plan appears. Freshness-only updates, source timestamps, random copy and tomorrow-only changes do not trigger edits. A stale/unpublished source leaves the last valid post intact. Refresh buttons and `/dtek` continue to request separate on-demand digests.

Initial delivery receipts now save `message_id`, `format`, destination fingerprint and `plan_hash`. Edits persist their own intent and outcome under the same day lock. Retrying an uncertain/interrupted edit is safe because it targets the same message; delays grow from five minutes to one hour, respecting `retry_after`. Definite unsupported-rich errors may fall back to basic HTML on the same message. Deleted, untracked or mismatched-target posts are never replaced by a new send. A corrupt state fails closed, and one domain's failure does not block another. The daily opener stays stable across edits.

Legacy sent receipts without message IDs report `untracked`. To adopt one, an operator must first verify the exact message ID, bot, chat and Kyiv date from Telegram history, back up its private receipt, and add `message_id`, `format` and the destination `target` fingerprint under its day lock. Leave `plan_hash` absent for a one-time synchronization; do not alter uncertain initial-send records or guess IDs. Preserve all delivery records and lock files.

## On-demand DTEK button

All DTEK event and schedule messages include `🔄 Оновити графік ДТЕК`. Any group member can click it. The bot acknowledges the click, fetches the latest published source and posts today's rich schedule in that configured group. This bypasses the local cache; the upstream mirror's publishing delay still applies. A source refresh already in progress or a failed/stale feed produces an unavailable warning instead of presenting cached data as a fresh retrieval. Request time and the DTEK plan timestamp are shown separately.

Each group has a persistent 60-second cooldown (longer when Telegram specifies `retry_after`). Unknown chats, bot/token mismatches and unsupported callback data cannot dispatch messages. This operation never changes monitoring rows or the daily digest receipt.

Before enabling polling, verify `getWebhookInfo` has an empty URL and that no other update consumer uses these tokens. Configure **only in production**, using Hestia's native commands after checking for existing matching jobs:

```sh
sudo /usr/local/hestia/bin/v-add-cron-job hobotix '*' '*' '*' '*' '*' 'php /home/hobotix/web/light.hobotix.dev/public_html/callbacks.php light.hobotix.dev'
sudo /usr/local/hestia/bin/v-add-cron-job hobotix '*' '*' '*' '*' '*' 'php /home/hobotix/web/light.hobotix.dev/public_html/callbacks.php light.charmpole.dance'
```

Each command starts a long-polling worker. A token-scoped private file lock makes subsequent cron launches exit while that worker is healthy. Workers recycle after an hour; Hestia starts a replacement within a minute. No public webhook is exposed. API failures stop a worker; the persisted polling cooldown prevents rapid retries. On later deployments, stop only these app-owner worker processes after advancing the release so Hestia reloads code/config promptly (otherwise they reload on hourly recycling). Preserve their locks and cursor files; do not remove a lock file while a worker holds it.

The poller persists each update offset **before** processing. Delivery is deliberately at most one attempt per update: a crash or uncertain network result may lose a click, but replay cannot duplicate its group message. Click again after the cooldown if needed. Corrupt private state fails closed. Idle cursors expire after 48 hours: beyond Telegram’s 24-hour update retention and before IDs can randomize after a quiet week ([API documentation](https://core.telegram.org/bots/api#update)). API backoff starts at response time. Atomic state replacement covers ordinary process crashes; no power-loss/exactly-once delivery guarantee is made. Polling offsets/cooldowns are bounded to one file per bot/group; no per-click file accumulation. Existing queued non-callback updates are acknowledged without action; new subscriptions request `callback_query` and `message`; ordinary chat messages are ignored.

## Data and message semantics

The source is DTEK via `uapowerguardkit/outage-data-ua` on GitHub. The repository moved from `Baskerville42`; direct file URLs must use the new owner. Published daily `fact.data` is used; weekly presets never stand in for an unpublished day. Hourly states are interpreted as half-hours. Kyiv DST, gaps, midnight and possible-outage states are handled explicitly. Collector errors or timestamps more than one minute ahead suppress confident forecasts.

Upstream preserves the JSON timestamp when a schedule is unchanged. If that timestamp is older than 20 minutes, Lightbot resolves the current upstream revision and reads both the region JSON and `STATUS.md` from that exact revision. A successful row for that region and a report timestamp within 20 minutes establish freshness; failed, missing, malformed or expired verification keeps the data stale. Offset-free timestamps in Kyiv's repeated clock hour are rejected as ambiguous. The verification time is saved in the private cache and expires independently of local downloads. A fresh JSON timestamp retains the existing fast path. All requests retain verified TLS and the same byte/time limits; the verification path uses at most four requests per region. Monitoring notifications still read cache only.

If observed OFF contradicts planned ON, the bot says the return time is unknown. An OFF-to-possible boundary and an unpublished tomorrow are never reported as confirmed restoration times. An all-ON published day differs from unavailable data. Missing data generates an honest morning digest once; sync later corrects that same post when a fresh daily plan becomes available.

Telegram sends native rich HTML with a basic HTML fallback only after an explicit unsupported-rich-format rejection. Arbitrary CSS/HTML widgets are not used: current production widgets are private-chat only, while these destinations are groups. TLS verification, request timeouts and API `ok` checks are enabled. Logs and receipts omit bot tokens and raw Telegram errors.

## Delivery limits

Morning delivery writes intent before dispatch and the outcome afterward under a domain/date lock. Sent, uncertain or interrupted initial sends are never automatically repeated. This favors avoiding duplicates over recovering a potentially lost initial message after a timeout. Edits retry idempotently against a known message ID. There is no promise of exactly-once delivery across network/process failures. Malformed delivery records fail closed; investigate them before restoring a known backup. A missing/stale schedule digest still counts as that day's initial post and can be updated in place after recovery.

Event delivery retains the previous ordering: send, then confirm the transition in MySQL. Notification failure does not block recording or the next domain. The pre-existing crash window between a successful Telegram send and database commit remains; event messages have no durable outbox/retry queue. Three consecutive matching changed observations confirm a change for each domain; initialization remains silent. Returning to the confirmed state resets the pending count. At one check per minute, confirmation occurs about two minutes after the first changed observation.

## Verification

Local tests use fixtures, temporary private directories, in-memory status persistence and a fake HTTP boundary. They never load production credentials, send real messages or update a live database:

```sh
php tests/run.php
php tools/preview-messages.php > /tmp/lightbot-previews.html
```

Browser preview typography is approximate; Telegram controls actual rendering. Refresh/status commands do not send Telegram or modify monitoring rows:

```sh
php schedule.php refresh
php schedule.php status
```

`php schedule.php sync` additionally edits tracked morning posts and is the five-minute production action. It must not be used for read-only inspection.

The explicitly requested release verification is **one combined message per group**, with labelled ON/OFF examples and today's freshly retrieved real DTEK plan. It starts with the owner's required greeting. It never changes measured state. Require a fresh, fully published day before sending:

```sh
php tools/verify-telegram.php --send --id=dtek-rich-20261110
```

Reuse the same ID on restart. Existing intent/receipt suppresses another send even if delivery was ambiguous. No cron entry should run this tool. Without `--send`, it prints message previews after refreshing the cache. A successful receipt includes the API method, message ID, group and source timestamps; success through `sendMessage` is a fallback, not proof of native rich delivery.

## Three-check database migration

Before deploying the three-check monitor to an existing database, back up `device_status` and apply `migrations/2026-11-19-three-consecutive-checks.sql` once. It adds `pending_count` with a default of zero; existing pending readings start a new three-reading streak after deployment. New installations use the updated `db-structure.sql` instead.

Apply the additive migration before advancing the code. The old monitor tolerates the extra column. Retain the column if reverting the code; removing it is unnecessary. Confirmed states and historical intervals are preserved.

## Release and rollback

Before deployment, back up private `config.php` and Hestia cron metadata with restrictive permissions outside the webroot. Record the old commit. Verify remote app owner/root, master branch, clean tree and expected baseline. Publish the tested commit to origin/master and fast-forward production to the pinned SHA as hobotix. Preserve vendor, config and runtime data. No schema import, recursive webroot sync or generic service restart.

Verify deployed SHA, tracked-file hashes, PHP syntax/autoload, database connectivity in a read-only transaction, Hestia metadata/effective cron and fresh schedule cache. Do not run `run.php` as a health check. Send the explicitly authorized combined verification only after those checks.

Rollback is a reviewed Git revert deployed by pinned fast-forward. Disable/remove only the new jobs through Hestia native commands if rolling back schedule support; restore the backed-up config as needed and preserve delivery records. Do not reset/clean production or rebuild cron from a hand-written crontab. Backups include unrelated cron definitions only for recovery; never restore over newer unrelated changes without review.

## Group command menu

Use `/dtek`, or `/dtek@sb_light_bot` in Hobotix and `/dtek@charmpole_bot` in Charmpole. Each command refreshes the source and sends the same rich digest as the inline button. Only configured groups are supported; commands addressed to another bot are ignored. Commands and buttons share one group cooldown. Repeated commands during that minute are silent; the inline button shows the remaining wait privately.

The worker obtains its username from Telegram at startup and accepts only new bot-command message entities. Edited messages, ordinary conversation and messages from bots do not trigger refreshes.

Register the menu explicitly on production as the app owner:

```sh
php tools/register-commands.php --apply
```

This preserves other commands in each configured chat's default-language command list and verifies the saved list. Global/private menus remain unchanged. Inspect language-specific and administrator command overrides before registration; those can take precedence. Registration is a release operation, never a cron job. Existing Hestia workers need restarting to subscribe to message updates and load command handling; preserve their cursors and locks.
