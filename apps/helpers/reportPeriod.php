<?php

final class ReportPeriod
{
    public static function normalize(array $input, string $default = 'month'): array
    {
        $period = (string) ($input['period'] ?? (isset($input['date_from']) || isset($input['date_to']) ? 'custom' : $default));
        if (!in_array($period, ['day', 'week', 'month', 'year', 'custom'], true)) {
            throw new InvalidArgumentException('Please select a valid reporting period.');
        }
        $reference = self::date((string) ($input['reference_date'] ?? date('Y-m-d')));
        if ($period === 'custom') {
            $from = self::date((string) ($input['date_from'] ?? date('Y-m-01')));
            $to = self::date((string) ($input['date_to'] ?? date('Y-m-t')));
        } else {
            $from = match ($period) {
                'week' => $reference->modify('-' . ((int) $reference->format('N') - 1) . ' days'),
                'month' => $reference->modify('first day of this month'),
                'year' => $reference->setDate((int) $reference->format('Y'), 1, 1),
                default => $reference,
            };
            $to = match ($period) {
                'week' => $from->modify('+6 days'),
                'month' => $from->modify('last day of this month'),
                'year' => $from->setDate((int) $from->format('Y'), 12, 31),
                default => $from,
            };
        }
        if ($from > $to) throw new InvalidArgumentException('The start date cannot be later than the end date.');
        if ($from->diff($to)->days > 1826) throw new InvalidArgumentException('Reports can cover a maximum of five years at a time.');
        return ['period' => $period, 'reference_date' => $reference->format('Y-m-d'),
            'date_from' => $from->format('Y-m-d'), 'date_to' => $to->format('Y-m-d')];
    }

    private static function date(string $value): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('Asia/Manila'));
        if (!$date || $date->format('Y-m-d') !== $value) throw new InvalidArgumentException('Please provide a valid report date range.');
        return $date;
    }
}
