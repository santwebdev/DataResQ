<?php
declare(strict_types=1);

namespace DataResQ;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;

final class OperationFilter
{
    public const STATUSES = ['queued', 'running', 'succeeded', 'failed', 'needs_review'];
    public const TYPES = ['backup' => 'Full backup (copy-only)', 'base' => 'Full backup', 'log_backup' => 'Transaction log backup', 'restore' => 'Restore'];
    public const FILTER_TYPES = ['backup' => 'Full backup', 'log_backup' => 'Transaction log backup', 'restore' => 'Restore'];

    public readonly array $values;
    public readonly array $parameters;
    public readonly string $where;

    public function __construct(array $query = [], string $timezone = 'UTC')
    {
        $values = [];
        foreach (['status', 'type', 'from', 'to'] as $key) {
            $value = $query[$key] ?? '';
            if (!is_string($value)) {
                throw new DomainException('Enter valid filters.');
            }
            $values[$key] = $value;
        }
        if ($values['status'] !== '' && !in_array($values['status'], self::STATUSES, true)) {
            throw new DomainException('Choose a valid operation status.');
        }
        if ($values['type'] === 'base') {
            $values['type'] = 'backup';
        }
        if ($values['type'] !== '' && !isset(self::FILTER_TYPES[$values['type']])) {
            throw new DomainException('Choose a valid operation type.');
        }

        $zone = new DateTimeZone($timezone);
        $utc = new DateTimeZone('UTC');
        $from = self::date($values['from'], $zone);
        $to = self::date($values['to'], $zone);
        if ($from !== null && $to !== null && $from > $to) {
            throw new DomainException('The start date must be on or before the end date.');
        }

        $criteria = [];
        $parameters = [];
        if ($values['status'] !== '') {
            $criteria[] = 'o.status = ?';
            $parameters[] = $values['status'];
        }
        if ($values['type'] === 'backup') {
            $criteria[] = "o.operation_type IN ('backup', 'base')";
        } elseif ($values['type'] !== '') {
            $criteria[] = 'o.operation_type = ?';
            $parameters[] = $values['type'];
        }
        if ($from !== null) {
            $criteria[] = 'o.created_at >= ?';
            $parameters[] = $from->setTimezone($utc)->format('Y-m-d H:i:s');
        }
        if ($to !== null) {
            $criteria[] = 'o.created_at < ?';
            $parameters[] = $to->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
        }

        $this->values = $values;
        $this->parameters = $parameters;
        $this->where = $criteria === [] ? '' : ' WHERE ' . implode(' AND ', $criteria);
    }

    private static function date(string $value, DateTimeZone $zone): ?DateTimeImmutable
    {
        if ($value === '') {
            return null;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            throw new DomainException('Enter valid start and end dates.');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone);
        if ($date === false || $date->format('Y-m-d') !== $value || $value < '0002-01-01' || $value > '9998-12-31') {
            throw new DomainException('Enter valid start and end dates.');
        }
        return $date;
    }
}
