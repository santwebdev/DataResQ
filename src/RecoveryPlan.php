<?php
declare(strict_types=1);

namespace DataResQ;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;

final class RecoveryPlan
{
    public static function requestedTime(string $input, string $timezone): string
    {
        $zone = new DateTimeZone($timezone);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', strlen($input) === 16 ? $input . ':00' : $input, $zone);
        $format = strlen($input) === 16 ? 'Y-m-d\TH:i' : 'Y-m-d\TH:i:s';
        if ($date === false || $date->format($format) !== $input) {
            throw new DomainException('Enter a valid recovery date and time in the display timezone.');
        }
        foreach ($zone->getTransitions($date->getTimestamp() - 86400, $date->getTimestamp() + 86400) ?: [] as $transition) {
            $other = $date->setTimestamp($date->getTimestamp() + $date->getOffset() - $transition['offset']);
            if ($other->getTimestamp() !== $date->getTimestamp() && $other->format($format) === $input) {
                throw new DomainException('Choose a recovery time outside the repeated daylight-saving hour.');
            }
        }
        $utc = $date->setTimezone(new DateTimeZone('UTC'));
        if ($utc > new DateTimeImmutable('now', new DateTimeZone('UTC')) || (int) $utc->format('Y') < 1753) {
            throw new DomainException('Choose a valid recovery time in the past.');
        }
        return $utc->format('Y-m-d H:i:s.v');
    }

    public static function at(array $media, string $utc, ?string $fullId = null): array
    {
        foreach (self::chains($media) as $chain) {
            if (($fullId !== null && strcasecmp($chain['full']['id'], $fullId) !== 0)
                || $chain['from'] > $utc || $chain['until'] <= $utc) {
                continue;
            }
            $plan = [$chain['full']];
            foreach ($chain['logs'] as $log) {
                $plan[] = $log;
                if (($log['header']['last_valid'] ?? '') > $utc) {
                    return $plan;
                }
            }
        }
        throw new DomainException('No verified full backup and continuous transaction log chain cover that recovery time.');
    }

    public static function windows(array $media): array
    {
        $cutoff = (new DateTimeImmutable('-72 hours', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.v');
        $windows = [];
        foreach (array_reverse(self::chains($media)) as $chain) {
            if ($chain['until'] <= $cutoff) {
                continue;
            }
            $from = max($chain['from'], $cutoff);
            $last = array_key_last($windows);
            if ($last !== null && $windows[$last]['until'] >= $from) {
                $windows[$last]['until'] = max($windows[$last]['until'], $chain['until']);
            } else {
                $windows[] = ['from' => $from, 'until' => $chain['until']];
            }
        }
        return $windows;
    }

    private static function chains(array $media): array
    {
        $full = $logs = [];
        foreach ($media as $backup) {
            $header = $backup['header'] ?? null;
            if ($header === null || !$header['point_in_time']) {
                continue;
            }
            if ($backup['operation_type'] === 'log_backup') {
                $logs[$header['family'] . $header['fork']][] = $backup;
            } elseif ($header['first_fork'] === $header['fork']) {
                $full[] = $backup;
            }
        }
        usort($full, static fn (array $a, array $b): int => strcmp($b['header']['finished'], $a['header']['finished']));
        foreach ($logs as &$group) {
            usort($group, static fn (array $a, array $b): int => strcmp($a['header']['first_lsn'], $b['header']['first_lsn']));
        }
        unset($group);

        $chains = [];
        foreach ($full as $backup) {
            $header = $backup['header'];
            $cursor = $header['last_lsn'];
            $from = (new DateTimeImmutable($header['finished'], new DateTimeZone('UTC')))
                ->modify('+1 millisecond')->format('Y-m-d H:i:s.v');
            $chain = ['full' => $backup, 'logs' => [], 'from' => $from, 'until' => $from];
            foreach ($logs[$header['family'] . $header['fork']] ?? [] as $log) {
                $entry = $log['header'];
                if (strcmp($entry['first_lsn'], $cursor) > 0) {
                    break;
                }
                // A log can cross a prior fork when this full backup already starts on its ending fork.
                if ($entry['first_fork'] !== $entry['fork'] && (!isset($entry['fork_point_lsn'])
                    || strcmp($entry['fork_point_lsn'], $cursor) > 0)) {
                    continue;
                }
                if (strcmp($entry['last_lsn'], $cursor) > 0) {
                    $chain['logs'][] = $log;
                    $cursor = $entry['last_lsn'];
                    $chain['until'] = max($chain['until'], $entry['last_valid'] ?? '');
                }
            }
            if ($chain['until'] > $chain['from']) {
                $chains[] = $chain;
            }
        }
        return $chains;
    }
}
