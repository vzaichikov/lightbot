<?php

namespace Hobotix\Lightbot;

use DateTimeImmutable;

final class ScheduleCache
{
    public function __construct(private RuntimeStore $store, private ?\Closure $fetch = null,
        private ?\Closure $fetchText = null) {}

    private function key(array $config): string
    {
        if (!isset(Schedule::SOURCES[$config['region'] ?? ''])
            || !preg_match('/\AGPV\d{1,2}\.[12]\z/', $config['group'] ?? '')) {
            throw new \InvalidArgumentException('Invalid DTEK configuration');
        }
        return 'schedule-' . $config['region'] . '-' . $config['group'];
    }

    public function read(array $config, DateTimeImmutable $now): array
    {
        try {
            $snapshot = $this->store->read($this->key($config));
            if (!is_array($snapshot) || !is_array($snapshot['data'] ?? null)
                || !is_array($snapshot['data']['slots'] ?? null)
                || !is_int($snapshot['data']['feed_updated_at'] ?? null)
                || !is_bool($snapshot['data']['collector_ok'] ?? null)
                || (array_key_exists('verified_at', $snapshot) && !is_int($snapshot['verified_at']))
                || ($snapshot['data']['region'] ?? null) !== $config['region']
                || ($snapshot['data']['group'] ?? null) !== $config['group']) {
                return self::unavailable();
            }
            $end = null;
            foreach ($snapshot['data']['slots'] as $slot) {
                if (!is_array($slot) || !is_int($slot['start'] ?? null) || !is_int($slot['end'] ?? null)
                    || $slot['end'] <= $slot['start'] || ($end !== null && $slot['start'] < $end)
                    || !in_array($slot['state'] ?? null, ['on', 'off', 'possible'], true)) {
                    return self::unavailable();
                }
                $end = $slot['end'];
            }
            return $this->freshness($snapshot, $now);
        } catch (\Throwable $e) {
            return self::unavailable();
        }
    }

    public static function unavailable(): array
    {
        return ['data' => null, 'stale' => true, 'error' => 'unavailable', 'checked_at' => null];
    }

    private function freshness(array $snapshot, DateTimeImmutable $now): array
    {
        $updated = $snapshot['data']['feed_updated_at'] ?? 0;
        $age = $now->getTimestamp() - ($snapshot['verified_at'] ?? $updated);
        $snapshot['stale'] = !empty($snapshot['error']) || empty($snapshot['data']['collector_ok'])
            || $age > 1200 || $age < -60 || $updated > $now->getTimestamp() + 60;
        return $snapshot;
    }

    public function refresh(array $config, DateTimeImmutable $now, bool $requireFetch = false): array
    {
        $key = $this->key($config);
        $lock = $this->store->lock($key);
        if ($lock === null) {
            return $requireFetch ? self::unavailable() : $this->read($config, $now);
        }
        try {
            $previous = $this->read($config, $now);
            try {
                $url = 'https://raw.githubusercontent.com/uapowerguardkit/outage-data-ua/main/data/' . $config['region'] . '.json';
                $raw = $this->fetch !== null ? ($this->fetch)($url) : self::fetch($url);
                $snapshot = ['data' => Schedule::normalize($raw, $config['region'], $config['group']),
                    'checked_at' => $now->getTimestamp(), 'error' => null];
                if ($snapshot['data']['collector_ok'] && $now->getTimestamp() - $snapshot['data']['feed_updated_at'] > 1200) {
                    $snapshot = $this->verified($config, $now);
                }
            } catch (\Throwable $e) {
                $snapshot = $previous;
                $snapshot['error'] = 'refresh_failed';
            }
            $snapshot = $this->freshness($snapshot, $now);
            $this->store->write($key, $snapshot);
            return $snapshot;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function fetch(string $url): array
    {
        return json_decode(self::fetchText($url), true, 64, JSON_THROW_ON_ERROR);
    }

    private function verified(array $config, DateTimeImmutable $now): array
    {
        $read = $this->fetchText ?? self::fetchText(...);
        $ref = json_decode($read('https://api.github.com/repos/uapowerguardkit/outage-data-ua/git/ref/heads/main'), true, 64, JSON_THROW_ON_ERROR);
        $revision = $ref['object']['sha'] ?? null;
        if (($ref['object']['type'] ?? null) !== 'commit' || !is_string($revision)
            || !preg_match('/\A[a-f0-9]{40}\z/', $revision)) {
            throw new \UnexpectedValueException('Invalid schedule revision');
        }
        $base = 'https://raw.githubusercontent.com/uapowerguardkit/outage-data-ua/' . $revision;
        $url = $base . '/data/' . $config['region'] . '.json';
        $raw = $this->fetch !== null ? ($this->fetch)($url) : self::fetch($url);
        $data = Schedule::normalize($raw, $config['region'], $config['group']);
        $verifiedAt = ScheduleVerification::parse($read($base . '/STATUS.md'), $config['region'], $now);
        return ['data' => $data, 'checked_at' => $now->getTimestamp(), 'verified_at' => $verifiedAt,
            'revision' => $revision, 'error' => null];
    }

    private static function fetchText(string $url): string
    {
        $body = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Accept: application/json'], CURLOPT_USERAGENT => 'Lightbot-DTEK/1.0',
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 2 * 1024 * 1024) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($ok === false || $status !== 200) {
            throw new \RuntimeException('Schedule fetch failed');
        }
        return $body;
    }
}
