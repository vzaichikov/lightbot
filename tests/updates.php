<?php
require __DIR__ . '/bootstrap.php';
use Hobotix\Lightbot\{MorningDigest, ScheduleCache, RuntimeStore, MessageComposer, TelegramClient};

function updateDomains(): array {
 return ['one.example' => ['label' => 'One', 'tg_token' => 'fake', 'tg_chat_id' => '-1',
  'dtek' => ['region' => 'kyiv-region', 'group' => 'GPV5.2']]];
}
function updateHarness(array &$raw, array &$calls, ?Closure $response = null, ?string $directory = null): array {
 $store = new RuntimeStore($directory ?? tempdir());
 $cache = new ScheduleCache($store, function() use (&$raw) { return $raw; });
 $telegram = new TelegramClient(function($method, $token, $payload) use (&$calls, $response) {
  $calls[] = ['method' => $method, 'token' => $token, 'payload' => $payload];
  return $response !== null ? $response($method, $token, $payload)
   : ['http' => 200, 'error' => false, 'body' => ['ok' => true, 'result' => ['message_id' => 123]]];
 });
 return [new MorningDigest($store, $cache, new MessageComposer(), $telegram), $cache, $store];
}
function updateKey(string $date = '2026-11-10', string $domain = 'one.example'): string {
 return 'digest-' . hash('sha256', $domain) . '-' . $date;
}
function publishUpdate(ScheduleCache $cache, array &$raw, string $time, array $hours): void {
 $raw = feed(hours: $hours);
 $raw['lastUpdated'] = at('2026-11-10 ' . $time)->format(DATE_ATOM);
 $cache->refresh(updateDomains()['one.example']['dtek'], at('2026-11-10 ' . $time));
}

test('after-noon schedule changes edit the original morning post exactly once', function() {
 $raw = feed(hours: [14 => 'no']); $calls = [];
 [$worker, $cache, $store] = updateHarness($raw, $calls);
 $worker->run(updateDomains(), at('2026-11-10 09:00'));
 $state = $store->read(updateKey());
 eq($state['message_id'] ?? null, 123); eq($state['format'] ?? null, 'rich');
 publishUpdate($cache, $raw, '14:00', [16 => 'no']);
 eq($worker->update(updateDomains(), at('2026-11-10 14:00'))['one.example'], 'updated');
 eq(array_column($calls, 'method'), ['sendRichMessage', 'editMessageText']);
 eq($calls[1]['payload']['message_id'], 123); has($calls[1]['payload']['rich_message']['html'], '15:00');
 eq($calls[1]['payload']['reply_markup']['inline_keyboard'][0][0]['callback_data'], 'dtek:refresh');
 eq($worker->update(updateDomains(), at('2026-11-10 14:05'))['one.example'], 'unchanged');
 eq(count($calls), 2);
 $worker->run(updateDomains(), at('2026-11-10 09:05')); eq(count($calls), 2);
});

test('heartbeat metadata and tomorrow-only changes cannot edit today morning post', function() {
 $raw = feed(hours: [14 => 'no']); $calls = []; [$worker, $cache] = updateHarness($raw, $calls);
 $worker->run(updateDomains(), at('2026-11-10 09:00'));
 publishUpdate($cache, $raw, '09:05', [14 => 'no']);
 $raw['fact']['update'] = '10.11.2026 09:05';
 $raw['fact']['data'] += feed('2026-11-11', [1 => 'no'])['fact']['data'];
 $cache->refresh(updateDomains()['one.example']['dtek'], at('2026-11-10 09:05'));
 eq($worker->update(updateDomains(), at('2026-11-10 09:05'))['one.example'], 'unchanged'); eq(count($calls), 1);
});

test('an unavailable morning post recovers in place when a daily plan becomes available', function() {
 $raw = []; $calls = []; [$worker, $cache] = updateHarness($raw, $calls);
 $worker->run(updateDomains(), at('2026-11-10 09:00'));
 has($calls[0]['payload']['rich_message']['html'], 'не підтверджено');
 publishUpdate($cache, $raw, '09:10', [14 => 'no']);
 eq($worker->update(updateDomains(), at('2026-11-10 09:10'))['one.example'], 'updated');
 eq(array_column($calls, 'method'), ['sendRichMessage', 'editMessageText']);
 has($calls[1]['payload']['rich_message']['html'], '<table compact>');
});

test('stale or unpublished plans cannot overwrite a valid post', function() {
 $raw = feed(hours: [14 => 'no']); $calls = []; [$worker, $cache] = updateHarness($raw, $calls);
 $worker->run(updateDomains(), at('2026-11-10 09:00'));
 publishUpdate($cache, $raw, '09:05', [16 => 'no']);
 eq($worker->update(updateDomains(), at('2026-11-10 09:26'))['one.example'], 'unavailable');
 $raw['lastUpdated'] = at('2026-11-10 09:30')->format(DATE_ATOM); $raw['fact']['data'] = [];
 $cache->refresh(updateDomains()['one.example']['dtek'], at('2026-11-10 09:30'));
 eq($worker->update(updateDomains(), at('2026-11-10 09:30'))['one.example'], 'unavailable'); eq(count($calls), 1);
});

test('cancellation of every outage replaces the post with the all-on plan', function() {
 $raw = feed(hours: [14 => 'no']); $calls = []; [$worker, $cache] = updateHarness($raw, $calls);
 $worker->run(updateDomains(), at('2026-11-10 09:00')); publishUpdate($cache, $raw, '09:10', []);
 eq($worker->update(updateDomains(), at('2026-11-10 09:10'))['one.example'], 'updated');
 has($calls[1]['payload']['rich_message']['html'], 'Планових відключень сьогодні не заплановано');
});

test('uncertain or interrupted edits retry the same message after backoff', function() {
 $raw = feed(hours: [14 => 'no']); $calls = []; $edits = 0;
 [$worker, $cache, $store] = updateHarness($raw, $calls, function($method) use (&$edits) {
  if ($method === 'editMessageText' && ++$edits === 1) return ['http' => 0, 'error' => true, 'body' => null];
  return ['http' => 200, 'error' => false, 'body' => ['ok' => true, 'result' => ['message_id' => 123]]];
 });
 $worker->run(updateDomains(), at('2026-11-10 09:00')); publishUpdate($cache, $raw, '14:00', [16 => 'no']);
 eq($worker->update(updateDomains(), at('2026-11-10 14:00'))['one.example'], 'uncertain');
 eq($worker->update(updateDomains(), at('2026-11-10 14:01'))['one.example'], 'cooldown');
 $state = $store->read(updateKey()); $state['update']['status'] = 'editing'; $store->write(updateKey(), $state);
 eq($worker->update(updateDomains(), at('2026-11-10 14:06'))['one.example'], 'updated');
 eq(array_column($calls, 'method'), ['sendRichMessage', 'editMessageText', 'editMessageText']);
 eq($calls[1]['payload'], $calls[2]['payload']);
});

test('edit retry_after applies even when another schedule change arrives', function() {
 $raw = feed(hours: [14 => 'no']); $calls = [];
 [$worker, $cache, $store] = updateHarness($raw, $calls, fn($method) => $method === 'editMessageText'
  ? ['http' => 429, 'error' => false, 'body' => ['ok' => false, 'error_code' => 429, 'parameters' => ['retry_after' => 900]]]
  : ['http' => 200, 'error' => false, 'body' => ['ok' => true, 'result' => ['message_id' => 123]]]);
 $worker->run(updateDomains(), at('2026-11-10 09:00')); publishUpdate($cache, $raw, '14:00', [16 => 'no']);
 eq($worker->update(updateDomains(), at('2026-11-10 14:00'))['one.example'], 'rejected');
 publishUpdate($cache, $raw, '14:10', [18 => 'no']);
 eq($worker->update(updateDomains(), at('2026-11-10 14:10'))['one.example'], 'cooldown'); eq(count($calls), 2);
 eq($worker->update(updateDomains(), at('2026-11-10 14:16'))['one.example'], 'rejected'); eq(count($calls), 3);
});

test('a reverted plan is restored after an uncertain edit may have reached Telegram', function() {
 $raw = feed(hours: [14 => 'no']); $calls = []; $edits = 0;
 [$worker, $cache] = updateHarness($raw, $calls, function($method) use (&$edits) {
  if ($method === 'editMessageText' && ++$edits === 1) return ['http' => 0, 'error' => true, 'body' => null];
  return ['http' => 200, 'error' => false, 'body' => ['ok' => true, 'result' => ['message_id' => 123]]];
 });
 $worker->run(updateDomains(), at('2026-11-10 09:00')); publishUpdate($cache, $raw, '14:00', [16 => 'no']);
 eq($worker->update(updateDomains(), at('2026-11-10 14:00'))['one.example'], 'uncertain');
 publishUpdate($cache, $raw, '14:06', [14 => 'no']);
 eq($worker->update(updateDomains(), at('2026-11-10 14:06'))['one.example'], 'updated');
 eq($calls[2]['payload']['rich_message']['html'], $calls[0]['payload']['rich_message']['html']);
});

test('a later rejected edit cannot erase uncertainty about an earlier applied edit', function() {
 $raw = feed(hours: [14 => 'no']); $calls = []; $edits = 0; $remote = '';
 [$worker, $cache] = updateHarness($raw, $calls, function($method, $token, $payload) use (&$edits, &$remote) {
  if ($method === 'editMessageText') {
   ++$edits;
   if ($edits === 2) return ['http' => 429, 'error' => false, 'body' => ['ok' => false, 'error_code' => 429]];
   $remote = $payload['rich_message']['html'];
   if ($edits === 1) return ['http' => 0, 'error' => true, 'body' => null];
  } else { $remote = $payload['rich_message']['html']; }
  return ['http' => 200, 'error' => false, 'body' => ['ok' => true, 'result' => ['message_id' => 123]]];
 });
 $worker->run(updateDomains(), at('2026-11-10 09:00'));
 publishUpdate($cache, $raw, '14:00', [16 => 'no']);
 eq($worker->update(updateDomains(), at('2026-11-10 14:00'))['one.example'], 'uncertain');
 publishUpdate($cache, $raw, '14:06', [18 => 'no']);
 eq($worker->update(updateDomains(), at('2026-11-10 14:06'))['one.example'], 'rejected');
 publishUpdate($cache, $raw, '14:12', [14 => 'no']);
 eq($worker->update(updateDomains(), at('2026-11-10 14:12'))['one.example'], 'updated');
 eq($remote, $calls[0]['payload']['rich_message']['html']);
 eq(array_column($calls, 'method'), ['sendRichMessage', 'editMessageText', 'editMessageText', 'editMessageText']);
});

test('updates cannot create missing posts or edit another date or destination', function() {
 $raw = feed(); $calls = []; [$worker, $cache, $store] = updateHarness($raw, $calls);
 eq($worker->update(updateDomains(), at('2026-11-10 08:59')), []);
 eq($worker->update(updateDomains(), at('2026-11-10 14:00'))['one.example'], 'missing'); eq(count($calls), 0);
 $worker->run(updateDomains(), at('2026-11-10 09:00')); publishUpdate($cache, $raw, '14:00', [16 => 'no']);
 $other = updateDomains(); $other['one.example']['tg_chat_id'] = '-2';
 eq($worker->update($other, at('2026-11-10 14:00'))['one.example'], 'target_changed');
 $other = updateDomains(); $other['one.example']['tg_token'] = 'new-bot';
 eq($worker->update($other, at('2026-11-10 14:00'))['one.example'], 'target_changed');
 eq($worker->update(updateDomains(), at('2026-11-11 00:00')), []);
 eq($worker->update(updateDomains(), at('2026-11-11 09:00'))['one.example'], 'missing'); eq(count($calls), 1);
});

test('legacy sent receipts are not guessed or resent and uncertain initial sends stay suppressed', function() {
 $raw = feed(); $calls = []; [$worker, $cache, $store] = updateHarness($raw, $calls);
 $worker->run(updateDomains(), at('2026-11-10 09:00')); publishUpdate($cache, $raw, '14:00', [16 => 'no']);
 $state = $store->read(updateKey()); unset($state['message_id'], $state['format'], $state['target'], $state['plan_hash']);
 $store->write(updateKey(), $state);
 eq($worker->update(updateDomains(), at('2026-11-10 14:00'))['one.example'], 'untracked');
 $state['status'] = 'uncertain'; $store->write(updateKey(), $state);
 eq($worker->update(updateDomains(), at('2026-11-10 14:00'))['one.example'], 'suppressed'); eq(count($calls), 1);
});

test('a day lock or corrupt edit state prevents any API edit', function() {
 $raw = feed(); $calls = []; [$worker, $cache, $store] = updateHarness($raw, $calls);
 $worker->run(updateDomains(), at('2026-11-10 09:00')); publishUpdate($cache, $raw, '14:00', [16 => 'no']);
 $lock = $store->lock(updateKey()); eq($worker->update(updateDomains(), at('2026-11-10 14:00'))['one.example'], 'locked');
 flock($lock, LOCK_UN); fclose($lock);
 $valid = $store->read(updateKey());
 foreach (['message_id', 'format', 'plan_hash', 'attempted_at', 'update'] as $field) {
  $bad = $valid; $bad[$field] = $field === 'update' ? [] : 'invalid'; $store->write(updateKey(), $bad);
  eq($worker->update(updateDomains(), at('2026-11-10 14:00'))['one.example'], 'error');
 }
 $bad = $valid; $bad['attempted_at'] = at('2026-11-09 09:00')->getTimestamp(); $store->write(updateKey(), $bad);
 eq($worker->update(updateDomains(), at('2026-11-10 14:00'))['one.example'], 'error');
 eq(count($calls), 1);
});

test('one failed edit does not block another domain', function() {
 $raw = feed(); $calls = [];
 [$worker, $cache] = updateHarness($raw, $calls, fn($method, $token, $payload) => $method === 'editMessageText' && $payload['chat_id'] === '-1'
  ? ['http' => 403, 'error' => false, 'body' => ['ok' => false, 'error_code' => 403]]
  : ['http' => 200, 'error' => false, 'body' => ['ok' => true, 'result' => ['message_id' => 123]]]);
 $domains = updateDomains(); $domains['two.example'] = $domains['one.example']; $domains['two.example']['tg_chat_id'] = '-2';
 $worker->run($domains, at('2026-11-10 09:00')); publishUpdate($cache, $raw, '14:00', [16 => 'no']);
 $result = $worker->update($domains, at('2026-11-10 14:00'));
 eq($result['one.example'], 'rejected'); eq($result['two.example'], 'updated');
 eq(array_column($calls, 'method'), ['sendRichMessage', 'sendRichMessage', 'editMessageText', 'editMessageText']);
});

test('basic fallback morning posts remain basic during schedule corrections', function() {
 $raw = feed(); $calls = [];
 [$worker, $cache, $store] = updateHarness($raw, $calls, fn($method) => $method === 'sendRichMessage'
  ? ['http' => 400, 'error' => false, 'body' => ['ok' => false, 'error_code' => 400, 'description' => 'Rich messages are not supported']]
  : ['http' => 200, 'error' => false, 'body' => ['ok' => true, 'result' => ['message_id' => 123]]]);
 $worker->run(updateDomains(), at('2026-11-10 09:00')); eq($store->read(updateKey())['format'], 'basic');
 publishUpdate($cache, $raw, '14:00', [16 => 'no']);
 eq($worker->update(updateDomains(), at('2026-11-10 14:00'))['one.example'], 'updated');
 eq(array_column($calls, 'method'), ['sendRichMessage', 'sendMessage', 'editMessageText']);
 has($calls[2]['payload']['text'], '15:00'); eq(isset($calls[2]['payload']['rich_message']), false);
});

test('an edit accepted before receipt persistence fails is retried idempotently', function() {
 $raw = feed(); $calls = []; $directory = tempdir(); $edits = 0;
 [$worker, $cache, $store] = updateHarness($raw, $calls, function($method) use ($directory, &$edits) {
  if ($method === 'editMessageText') {
   if (++$edits === 1) chmod($directory, 0500);
   else return ['http' => 400, 'error' => false, 'body' => ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: message is not modified']];
  }
  return ['http' => 200, 'error' => false, 'body' => ['ok' => true, 'result' => ['message_id' => 123]]];
 }, $directory);
 try {
  $worker->run(updateDomains(), at('2026-11-10 09:00')); publishUpdate($cache, $raw, '14:00', [16 => 'no']);
  eq($worker->update(updateDomains(), at('2026-11-10 14:00'))['one.example'], 'error');
  eq($store->read(updateKey())['update']['status'], 'editing'); chmod($directory, 0700);
  eq($worker->update(updateDomains(), at('2026-11-10 14:06'))['one.example'], 'updated');
  eq($worker->update(updateDomains(), at('2026-11-10 14:10'))['one.example'], 'unchanged');
  eq(array_column($calls, 'method'), ['sendRichMessage', 'editMessageText', 'editMessageText']);
 } finally { chmod($directory, 0700); }
});
