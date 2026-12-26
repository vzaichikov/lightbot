<?php
require __DIR__ . '/bootstrap.php';
use Hobotix\Lightbot\{Schedule, ScheduleCache, ScheduleVerification, RuntimeStore};

function verificationReport(): string {
 return "**🟠 Часткове оновлення** · 10.11.2026 12:00:10 за Києвом · Перевірено 21 із 21 регіонів\n"
  . "| [Київ](images/kyiv/) | 10.11.2026 12:00:00 | 532 | 0 | ✅ Без змін |\n"
  . "| [Київська область](images/kyiv-region/) | 10.11.2026 12:00:02 | 100 | 0 | ✅ Без змін |\n";
}
function verificationTransport(string $report, array &$urls, string $revision = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'): Closure {
 return function(string $url) use ($report, &$urls, $revision): string {
  $urls[] = $url;
  if ($url === 'https://api.github.com/repos/uapowerguardkit/outage-data-ua/git/ref/heads/main') {
   return json_encode(['object' => ['type' => 'commit', 'sha' => $revision]]);
  }
  if ($url === 'https://raw.githubusercontent.com/uapowerguardkit/outage-data-ua/' . $revision . '/STATUS.md') return $report;
  throw new RuntimeException('Unexpected verification URL');
 };
}

test('recent regional verification restores unchanged daily schedules for both groups', function() {
 foreach (['kyiv-region' => 'GPV5.2', 'kyiv' => 'GPV14.1'] as $region => $group) {
  $raw = feed('2026-11-10', [14 => 'no'], $region, $group);
  $urls = [];
  $cache = new ScheduleCache(new RuntimeStore(tempdir()), function($url) use ($raw, &$urls) { $urls[] = $url; return $raw; }, verificationTransport(verificationReport(), $urls));
  $config = ['region' => $region, 'group' => $group];
  $snapshot = $cache->refresh($config, at('2026-11-10 12:00:15'));
  eq($snapshot['stale'], false);
  eq(Schedule::day($snapshot, at('2026-11-10 12:00:15'))['status'], 'published');
  has(Schedule::forecast($snapshot, true, at('2026-11-10 12:00:15')), '13:00');
  eq($snapshot['verified_at'], at($region === 'kyiv' ? '2026-11-10 12:00:00' : '2026-11-10 12:00:02')->getTimestamp());
  eq(in_array('https://raw.githubusercontent.com/uapowerguardkit/outage-data-ua/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa/data/' . $region . '.json', $urls, true), true);
  eq($cache->read($config, at('2026-11-10 12:21'))['stale'], true);
 }
});

test('verification pins the schedule and report to the same revision', function() {
 $urls = [];
 $cache = new ScheduleCache(new RuntimeStore(tempdir()), function($url) use (&$urls) {
  $urls[] = $url;
  return feed(hours: str_contains($url, '/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa/') ? [14 => 'no'] : [15 => 'no']);
 }, verificationTransport(verificationReport(), $urls));
 $snapshot = $cache->refresh(['region' => 'kyiv-region', 'group' => 'GPV5.2'], at('2026-11-10 12:00:15'));
 eq($snapshot['stale'], false);
 has(Schedule::forecast($snapshot, true, at('2026-11-10 12:00:15')), '13:00');
 eq(in_array('https://raw.githubusercontent.com/uapowerguardkit/outage-data-ua/main/STATUS.md', $urls, true), false);
});

test('verification rejects failed missing duplicate malformed stale and future regional reports', function() {
 $valid = verificationReport();
 $cases = [
  str_replace('✅ Без змін', '❌ Не оновлено: парсинг', $valid),
  str_replace('✅ Без змін', 'Не перевірявся', $valid),
  str_replace('images/kyiv-region/', 'images/odesa/', $valid),
  $valid . "| [Дублікат](images/kyiv-region/) | 10.11.2026 12:00:02 | 100 | 0 | ✅ Без змін |\n",
  str_replace('10.11.2026 12:00:02', '31.11.2026 12:00:02', $valid),
  str_replace('10.11.2026 12:00:02', '10.11.2026 11:39:00', $valid),
  str_replace('10.11.2026 12:00:02', '10.11.2026 12:02:00', $valid),
  str_replace('10.11.2026 12:00:10', '10.11.2026 11:39:00', $valid),
  str_replace('10.11.2026 12:00:10', '10.11.2026 12:02:00', $valid),
  str_replace('за Києвом', 'invalid header', $valid),
 ];
 foreach ($cases as $report) {
  throws(fn() => ScheduleVerification::parse($report, 'kyiv-region', at('2026-11-10 12:00:15')));
 }
 eq(ScheduleVerification::parse(str_replace('✅ Без змін', '✅ Оновлено', $valid), 'kyiv-region', at('2026-11-10 12:00:15')), at('2026-11-10 12:00:02')->getTimestamp());
});

test('successful verification of another region cannot refresh a failed region', function() {
 $report = str_replace('| 100 | 0 | ✅ Без змін', '| 100 | 0 | ❌ Не оновлено: рендер', verificationReport());
 eq(ScheduleVerification::parse($report, 'kyiv', at('2026-11-10 12:00:15')), at('2026-11-10 12:00:00')->getTimestamp());
 throws(fn() => ScheduleVerification::parse($report, 'kyiv-region', at('2026-11-10 12:00:15')));
});

test('repeated Kyiv clock-hour timestamps cannot revive verification in the second occurrence', function() {
 $report = str_replace(['10.11.2026 12:00:10', '10.11.2026 12:00:00', '10.11.2026 12:00:02'],
  ['25.10.2026 03:10:10', '25.10.2026 03:10:00', '25.10.2026 03:10:02'], verificationReport());
 foreach (['2026-10-25T03:10:15+03:00', '2026-10-25T03:10:15+02:00'] as $now) {
  throws(fn() => ScheduleVerification::parse($report, 'kyiv-region', new DateTimeImmutable($now)));
 }
});

test('new local fetches cannot extend expired upstream verification', function() {
 $urls = [];
 $cache = new ScheduleCache(new RuntimeStore(tempdir()), fn() => feed(), verificationTransport(verificationReport(), $urls));
 $config = ['region' => 'kyiv-region', 'group' => 'GPV5.2'];
 eq($cache->refresh($config, at('2026-11-10 12:19'))['stale'], false);
 $snapshot = $cache->refresh($config, at('2026-11-10 12:21'));
 eq($snapshot['stale'], true);
 eq($snapshot['error'], 'refresh_failed');
 eq($snapshot['verified_at'], at('2026-11-10 12:00:02')->getTimestamp());
});

test('verification failures and invalid revisions preserve stale cache without forecasts', function() {
 foreach (['unavailable', 'invalid-revision', 'invalid-report'] as $mode) {
  $urls = [];
  $transport = $mode === 'unavailable' ? fn() => throw new RuntimeException('network')
   : verificationTransport($mode === 'invalid-report' ? 'invalid' : verificationReport(), $urls, $mode === 'invalid-revision' ? '../main' : str_repeat('a', 40));
  $cache = new ScheduleCache(new RuntimeStore(tempdir()), fn() => feed(), $transport);
  $config = ['region' => 'kyiv-region', 'group' => 'GPV5.2'];
  eq($cache->refresh($config, at('2026-11-10 09:00'))['stale'], false);
  $snapshot = $cache->refresh($config, at('2026-11-10 12:00:15'));
  eq($snapshot['stale'], true); eq($snapshot['error'], 'refresh_failed');
  has(Schedule::forecast($snapshot, true, at('2026-11-10 12:00:15')), 'не підтверджено');
 }
});

test('regional verification cannot override failed collectors or future feed timestamps', function() {
 foreach (['collector', 'future'] as $mode) {
  $urls = [];
  $cache = new ScheduleCache(new RuntimeStore(tempdir()), function($url) use ($mode) {
   $raw = feed();
   if (str_contains($url, '/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa/')) {
    if ($mode === 'collector') $raw['lastUpdateStatus']['ok'] = false;
    else $raw['lastUpdated'] = at('2026-11-10 12:02')->format(DATE_ATOM);
   }
   return $raw;
  }, verificationTransport(verificationReport(), $urls));
  eq($cache->refresh(['region' => 'kyiv-region', 'group' => 'GPV5.2'], at('2026-11-10 12:00:15'))['stale'], true);
 }
});

test('malformed cached verification cannot make old data appear fresh', function() {
 $urls = []; $store = new RuntimeStore(tempdir());
 $cache = new ScheduleCache($store, fn() => feed(), verificationTransport(verificationReport(), $urls));
 $config = ['region' => 'kyiv-region', 'group' => 'GPV5.2'];
 $cache->refresh($config, at('2026-11-10 12:00:15'));
 $snapshot = $store->read('schedule-kyiv-region-GPV5.2');
 $snapshot['verified_at'] = '12:00'; $store->write('schedule-kyiv-region-GPV5.2', $snapshot);
 eq($cache->read($config, at('2026-11-10 12:00:15'))['stale'], true);
});
