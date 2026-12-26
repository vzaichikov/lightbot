<?php

namespace Hobotix\Lightbot;

use DateTimeImmutable;
use DateTimeZone;

/** Upstream leaves unchanged JSON untouched; STATUS.md records successful polls. */
final class ScheduleVerification
{
    public static function parse(string $report, string $region, DateTimeImmutable $now): int
    {
        if (!isset(Schedule::SOURCES[$region])) {
            throw new \UnexpectedValueException('Unknown verification region');
        }
        $stamp = '(\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}:\d{2})';
        if (preg_match_all('/^\*\*[^\r\n]+\*\* · ' . $stamp . ' за Києвом · Перевірено \d+ із \d+ регіонів\r?$/mu', $report, $headers) !== 1) {
            throw new \UnexpectedValueException('Invalid verification report');
        }
        $link = '\]\(images/' . preg_quote($region, '~') . '/\)';
        if (preg_match_all('~^\| \[[^\r\n]+?' . $link . ' \|[^\r\n]*$~mu', $report, $rows) !== 1
            || !preg_match('~^\| \[[^\r\n]+?' . $link . ' \| ' . $stamp
                . ' \| \d+ \| \d+ \| ✅ (?:Без змін|Оновлено)(?: · розкладу на сьогодні немає)? \|\r?$~u', $rows[0][0], $row)) {
            throw new \UnexpectedValueException('Regional verification unavailable');
        }
        $reportAt = self::timestamp($headers[1][0], $now);
        $regionAt = self::timestamp($row[1], $now);
        if ($regionAt > $reportAt + 60) {
            throw new \UnexpectedValueException('Inconsistent verification timestamps');
        }
        return min($reportAt, $regionAt);
    }

    private static function timestamp(string $value, DateTimeImmutable $now): int
    {
        $zone = new DateTimeZone('Europe/Kyiv');
        $time = DateTimeImmutable::createFromFormat('!d.m.Y H:i:s', $value, $zone);
        if ($time === false || $time->format('d.m.Y H:i:s') !== $value) {
            throw new \UnexpectedValueException('Invalid verification timestamp');
        }
        // The report has no UTC offset; either occurrence of a repeated hour is ambiguous.
        $candidates = [];
        foreach ($zone->getTransitions($time->getTimestamp() - 86400, $time->getTimestamp() + 86400) as $transition) {
            $epoch = $time->getTimestamp() + $time->getOffset() - $transition['offset'];
            if ((new DateTimeImmutable('@' . $epoch))->setTimezone($zone)->format('d.m.Y H:i:s') === $value) {
                $candidates[$epoch] = true;
            }
        }
        if (count($candidates) !== 1) {
            throw new \UnexpectedValueException('Ambiguous verification timestamp');
        }
        $age = $now->getTimestamp() - $time->getTimestamp();
        if ($age > 1200 || $age < -60) {
            throw new \UnexpectedValueException('Expired verification timestamp');
        }
        return $time->getTimestamp();
    }
}
