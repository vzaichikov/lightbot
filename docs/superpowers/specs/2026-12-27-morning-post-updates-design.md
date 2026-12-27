# Automatic morning post updates

The user requested that morning DTEK posts update automatically when the schedule changes, and authorized implementation and deployment.

## Behavior

Keep one morning post per domain and Kyiv date. Save the sent message ID, transport format, destination identity and a fingerprint of today's normalized schedule. After each five-minute source refresh, edit that same post when today's published outage or possible-outage intervals change. Recover an initially unavailable morning post when a verified daily plan becomes available. Unchanged intervals and tomorrow-only changes do not trigger edits. Updates run from 09:00 until midnight; they never create a missing post or edit a previous day's post.

Only fresh, fully published plans may replace a post. Preserve existing collector/freshness checks, the initial-send duplicate protection, and private atomic state/locking. Persist edit intent before requesting Telegram. Retrying an edit is safe because it targets the same message; back off from five minutes to one hour and honor Telegram retry_after. A missing/deleted message never causes a replacement send.

## Approach

Edit the original post in place, using Telegram editMessageText with rich_message or basic HTML according to its saved format. Telegram documents both formats at https://core.telegram.org/bots/api#editmessagetext. A correction-message approach leaves the old post wrong and creates extra posts; manual refresh does not meet the requested automatic behavior. In-place editing is the implementation choice for the authorized outcome.

Add schedule.php sync, which refreshes source caches and reconciles tracked morning posts. Change only Lightbot's existing five-minute Hestia refresh job to sync. Keep refresh/status usable without Telegram delivery side effects. No dependencies or database migrations are needed; retain PHP 8.3+ and existing runtime storage.

Today's existing receipts lack message IDs. During deployment, back them up and adopt only the two morning posts verified from Telegram history on 2026-12-27. Charmpole's supergroup message ID 235 is shared with the Bot API. Hobotix's user-account history ID 1287669 is not portable: recover its bot-side message ID from the verified post's callback query while holding that bot's polling lock, acknowledge that maintenance click without creating a new group post, and preserve normal processing/cursors for other updates. Their first synchronization corrects their contents; future morning sends save their own IDs automatically. Do not infer IDs or resend an untracked legacy post.

Keep the daily opener stable across edits. An edit failure must not prevent processing the other domain. Verify isolated behavior, a fresh-context review, production tests, today's successful edits, unchanged-plan suppression, and the effective Hestia job.
