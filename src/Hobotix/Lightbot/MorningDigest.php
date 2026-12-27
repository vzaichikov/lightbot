<?php

namespace Hobotix\Lightbot;

use DateTimeImmutable;

final class MorningDigest
{
    public function __construct(
        private RuntimeStore $store,
        private ScheduleCache $cache,
        private MessageComposer $composer,
        private TelegramClient $telegram,
    ) {}

    public function run(array $domains, DateTimeImmutable $now): array
    {
        $now = Schedule::local($now);
        $hour = (int)$now->format('G');
        if ($hour < 9 || $hour >= 12) {
            return [];
        }
        $results = [];
        foreach ($domains as $domain => $config) {
            if (empty($config['tg_token']) || empty($config['tg_chat_id']) || empty($config['dtek'])) {
                $results[$domain] = 'disabled';
                continue;
            }
            $key = 'digest-' . hash('sha256', $domain) . '-' . $now->format('Y-m-d');
            $lock = null;
            try {
                $lock = $this->store->lock($key);
                if ($lock === null) {
                    $results[$domain] = 'locked';
                    continue;
                }
                $state = $this->store->read($key);
                if ($state !== null) {
                    self::validate($state);
                    if ($state['status'] !== 'rejected' || $state['attempts'] >= 3
                        || $state['next_attempt'] > $now->getTimestamp()) {
                        $results[$domain] = 'suppressed';
                        continue;
                    }
                }
                $snapshot = $this->cache->refresh($config['dtek'], $now);
                $message = $this->composer->digest($domain, $config, $snapshot, $now);
                $state = ['status' => 'sending', 'attempts' => ($state['attempts'] ?? 0) + 1,
                    'next_attempt' => 0, 'attempted_at' => $now->getTimestamp(),
                    'target' => self::target($config), 'plan_hash' => self::planHash($config, $snapshot, $now)];
                // Intent must persist BEFORE dispatch. Interrupted/uncertain sends never retry.
                $this->store->write($key, $state);
                $delivery = $this->telegram->send($config['tg_token'], (string)$config['tg_chat_id'], $message);
                $state['status'] = $delivery['status'];
                $state['next_attempt'] = $now->getTimestamp() + max(300, $delivery['retry_after']);
                $state['code'] = $delivery['code'];
                if ($delivery['status'] === 'sent') {
                    $state['message_id'] = $delivery['message_id'];
                    $state['format'] = $delivery['method'] === 'sendMessage' ? 'basic' : 'rich';
                }
                $this->store->write($key, $state);
                $results[$domain] = $delivery['status'];
            } catch (\Throwable $e) {
                // Do not overwrite persisted intent when saving the outcome fails.
                $results[$domain] = 'error';
            } finally {
                if (is_resource($lock)) {
                    flock($lock, LOCK_UN);
                    fclose($lock);
                }
            }
        }
        return $results;
    }

    /** Reconcile today's tracked morning posts; source fetching belongs to the caller. */
    public function update(array $domains, DateTimeImmutable $now): array
    {
        $now = Schedule::local($now);
        if ((int)$now->format('G') < 9) {
            return [];
        }
        $results = [];
        foreach ($domains as $domain => $config) {
            if (empty($config['tg_token']) || empty($config['tg_chat_id']) || empty($config['dtek'])) {
                $results[$domain] = 'disabled';
                continue;
            }
            $key = 'digest-' . hash('sha256', $domain) . '-' . $now->format('Y-m-d');
            $lock = null;
            try {
                $lock = $this->store->lock($key);
                if ($lock === null) {
                    $results[$domain] = 'locked';
                    continue;
                }
                $state = $this->store->read($key);
                if ($state === null) {
                    $results[$domain] = 'missing';
                    continue;
                }
                self::validate($state);
                if ($state['status'] !== 'sent') {
                    $results[$domain] = 'suppressed';
                    continue;
                }
                if (!is_int($state['attempted_at'] ?? null)
                    || Schedule::instant($state['attempted_at'])->format('Y-m-d') !== $now->format('Y-m-d')) {
                    throw new \UnexpectedValueException('Digest date does not match');
                }
                if (!isset($state['message_id'], $state['format'], $state['target'])) {
                    $results[$domain] = 'untracked';
                    continue;
                }
                if ($state['target'] !== self::target($config)) {
                    $results[$domain] = 'target_changed';
                    continue;
                }
                $snapshot = $this->cache->read($config['dtek'], $now);
                if (Schedule::day($snapshot, $now)['status'] !== 'published') {
                    $results[$domain] = 'unavailable';
                    continue;
                }
                $hash = self::planHash($config, $snapshot, $now);
                $pending = $state['update'] ?? null;
                $mayHaveApplied = ($pending['remote_uncertain'] ?? false)
                    || in_array($pending['status'] ?? '', ['editing', 'uncertain'], true);
                if (($state['plan_hash'] ?? null) === $hash && !$mayHaveApplied) {
                    $results[$domain] = 'unchanged';
                    continue;
                }
                if (($pending['next_attempt'] ?? 0) > $now->getTimestamp()) {
                    $results[$domain] = 'cooldown';
                    continue;
                }
                $attempts = ($pending['plan_hash'] ?? null) === $hash ? min(1000, $pending['attempts'] + 1) : 1;
                $delay = min(3600, 300 * 2 ** min(4, $attempts - 1));
                $state['update'] = ['status' => 'editing', 'plan_hash' => $hash, 'attempts' => $attempts,
                    'attempted_at' => $now->getTimestamp(), 'next_attempt' => $now->getTimestamp() + $delay,
                    'remote_uncertain' => true];
                $message = $this->composer->digest($domain, $config, $snapshot, $now);
                $this->store->write($key, $state);
                $started = hrtime(true);
                $delivery = $this->telegram->edit($config['tg_token'], (string)$config['tg_chat_id'],
                    $state['message_id'], $message, $state['format']);
                $respondedAt = $now->getTimestamp() + (int)ceil((hrtime(true) - $started) / 1000000000);
                $state['update']['status'] = $delivery['status'];
                $state['update']['remote_uncertain'] = $delivery['status'] !== 'sent'
                    && ($mayHaveApplied || $delivery['status'] === 'uncertain');
                $state['update']['code'] = $delivery['code'];
                $state['update']['next_attempt'] = $respondedAt + max($delay, $delivery['retry_after']);
                if ($delivery['status'] === 'sent') {
                    $state['plan_hash'] = $hash;
                    $state['format'] = $delivery['format'];
                    $state['updated_at'] = $respondedAt;
                    $state['update']['next_attempt'] = 0;
                }
                $this->store->write($key, $state);
                $results[$domain] = $delivery['status'] === 'sent' ? 'updated' : $delivery['status'];
            } catch (\Throwable $e) {
                $results[$domain] = 'error';
            } finally {
                if (is_resource($lock)) {
                    flock($lock, LOCK_UN);
                    fclose($lock);
                }
            }
        }
        return $results;
    }

    private static function target(array $config): string
    {
        return hash('sha256', $config['tg_token'] . ':' . $config['tg_chat_id']);
    }

    private static function planHash(array $config, array $snapshot, DateTimeImmutable $now): string
    {
        return hash('sha256', json_encode([$now->format('Y-m-d'), $config['dtek']['region'],
            $config['dtek']['group'], Schedule::day($snapshot, $now)], JSON_THROW_ON_ERROR));
    }

    private static function validate(array $state): void
    {
        if (!in_array($state['status'] ?? null, ['sending', 'sent', 'uncertain', 'rejected'], true)
            || !is_int($state['attempts'] ?? null) || $state['attempts'] < 1
            || !is_int($state['next_attempt'] ?? null) || $state['next_attempt'] < 0) {
            throw new \UnexpectedValueException('Invalid digest state');
        }
        foreach (['target', 'plan_hash'] as $field) {
            if (array_key_exists($field, $state) && (!is_string($state[$field]) || !preg_match('/\A[a-f0-9]{64}\z/', $state[$field]))) {
                throw new \UnexpectedValueException('Invalid digest identity');
            }
        }
        if ((array_key_exists('message_id', $state) && (!is_int($state['message_id']) || $state['message_id'] < 1))
            || (array_key_exists('format', $state) && !in_array($state['format'], ['rich', 'basic'], true))) {
            throw new \UnexpectedValueException('Invalid digest message');
        }
        if (array_key_exists('update', $state)) {
            $edit = $state['update'];
            if (!is_array($edit) || !in_array($edit['status'] ?? null, ['editing', 'sent', 'uncertain', 'rejected'], true)
                || !is_string($edit['plan_hash'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/', $edit['plan_hash'])
                || !is_int($edit['attempts'] ?? null) || $edit['attempts'] < 1
                || (array_key_exists('remote_uncertain', $edit) && !is_bool($edit['remote_uncertain']))
                || !is_int($edit['next_attempt'] ?? null) || $edit['next_attempt'] < 0) {
                throw new \UnexpectedValueException('Invalid digest edit');
            }
        }
    }
}
