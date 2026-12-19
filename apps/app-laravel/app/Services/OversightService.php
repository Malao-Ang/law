<?php

namespace App\Services;

use App\Services\MasterData\EnforcementStatuses;
use App\Services\Storage\MongoBlobStore;
use Illuminate\Support\Carbon;
use RuntimeException;

final class OversightService
{
    /** Age buckets (days overdue) for the executive dashboard, in display order. */
    private const OVERDUE_AGE_BUCKETS = [
        ['key' => '1_30', 'label' => '1-30 วัน', 'min' => 1, 'max' => 30],
        ['key' => '31_90', 'label' => '31-90 วัน', 'min' => 31, 'max' => 90],
        ['key' => '91_180', 'label' => '91-180 วัน', 'min' => 91, 'max' => 180],
        ['key' => 'over_180', 'label' => 'มากกว่า 180 วัน', 'min' => 181, 'max' => null],
    ];

    /** @var array<string, array<int, array{sections: array<int, string>}>>|null */
    private ?array $issuedFollowUpIndex = null;
    /** @var array<int, string> */
    private const MONTHS = [
        1 => 'มกราคม',
        2 => 'กุมภาพันธ์',
        3 => 'มีนาคม',
        4 => 'เมษายน',
        5 => 'พฤษภาคม',
        6 => 'มิถุนายน',
        7 => 'กรกฎาคม',
        8 => 'สิงหาคม',
        9 => 'กันยายน',
        10 => 'ตุลาคม',
        11 => 'พฤศจิกายน',
        12 => 'ธันวาคม',
    ];

    /** Max months allowed in a custom compliance-trend range, to keep the chart readable. */
    private const TREND_MAX_MONTHS = 36;

    public function __construct(
        private readonly MongoBlobStore $blob,
        private readonly EnforcementStatuses $enforcementStatuses,
        private readonly MasterData\UnitStore $units,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(?\Illuminate\Http\Request $request = null): array
    {
        $records = $this->records($request ?? request());
        $tracked = array_values(array_filter($records, static fn (array $row): bool => $row['tracked']));

        $onTime = 0;
        $late = 0;
        foreach ($tracked as $row) {
            $result = $this->publicationResult($row);
            if ($result === 'on_time') {
                $onTime++;
            } elseif ($result === 'late') {
                $late++;
            }
        }

        $closedWithDeadline = $onTime + $late;
        $items = array_map($this->publicItem(...), $records);
        $nextMonth = array_values(array_filter($items, static fn (array $row): bool => $row['in_next_month']));
        usort($nextMonth, static fn (array $a, array $b): int => strcmp((string) $a['next_action_date'], (string) $b['next_action_date']));

        return [
            'as_of' => $this->today()->toDateString(),
            'next_month_label' => $this->nextMonthLabel(),
            'reminder_days' => $this->reminderDays(),
            'statuses' => $this->statusOptions(),
            'totals' => [
                'tracked' => count($tracked),
                'overdue_publication' => count(array_filter($records, static fn (array $row): bool => $row['overdue'])),
                'on_time' => $onTime,
                'late' => $late,
                'compliance_rate' => $closedWithDeadline === 0 ? null : round($onTime / $closedWithDeadline * 100, 1),
            ],
            'by_status' => $this->countByStatus($tracked),
            'next_month' => $nextMonth,
            'items' => $this->sortItems($items),
        ];
    }

    /**
     * Executive dashboard: overdue count, compliance rate (counts still-overdue
     * items as "not on time"), 12-month trend, overdue age buckets, per-unit
     * breakdown (caller decides whether to show it), and the two drill-down
     * lists. Reuses records()/present(); does not touch summary()'s numbers.
     *
     * @return array<string, mixed>
     */
    public function dashboard(?\Illuminate\Http\Request $request = null): array
    {
        $records = $this->records($request ?? request());
        $tracked = array_values(array_filter($records, static fn (array $row): bool => $row['tracked']));

        $onTime = 0;
        $late = 0;
        $overdueCount = 0;
        $overdueAgeCounts = array_fill_keys(array_column(self::OVERDUE_AGE_BUCKETS, 'key'), 0);
        $overdueItems = [];
        $byUnit = [];

        foreach ($records as $row) {
            $unitCode = is_string($row['owner_unit_code'] ?? null) ? $row['owner_unit_code'] : null;
            $unitName = $unitCode !== null ? ($this->units->find($unitCode)['name'] ?? $unitCode) : 'ไม่ระบุหน่วยงาน';
            $unitKey = $unitCode ?? '_unassigned';
            $byUnit[$unitKey] ??= ['unit_code' => $unitCode, 'unit_name' => $unitName, 'overdue' => 0, 'on_time' => 0, 'late' => 0];

            $result = $this->publicationResult($row);
            if ($result === 'on_time') {
                $onTime++;
                $byUnit[$unitKey]['on_time']++;
            } elseif ($result === 'late') {
                $late++;
                $byUnit[$unitKey]['late']++;
            }

            if ($row['overdue']) {
                $overdueCount++;
                $byUnit[$unitKey]['overdue']++;
                $daysOverdue = $row['days_left'] === null ? 0 : abs((int) $row['days_left']);
                foreach (self::OVERDUE_AGE_BUCKETS as $bucket) {
                    if ($daysOverdue >= $bucket['min'] && ($bucket['max'] === null || $daysOverdue <= $bucket['max'])) {
                        $overdueAgeCounts[$bucket['key']]++;
                        break;
                    }
                }
                $overdueItems[] = [
                    'document_id' => $row['document_id'],
                    'title' => $row['title'],
                    'law_type' => $row['law_type'],
                    'unit_name' => $unitName,
                    'due_date' => $row['due_date'],
                    'due_label' => $row['due_label'],
                    'days_overdue' => $daysOverdue,
                    'status' => $row['status'],
                    'responsible_name' => $row['primary']['name'] ?? '',
                ];
            }
        }

        usort($overdueItems, static fn (array $a, array $b): int => $b['days_overdue'] <=> $a['days_overdue']);

        $items = array_map($this->publicItem(...), $records);
        $nextMonthItems = array_values(array_filter($items, static fn (array $row): bool => $row['in_next_month']));
        usort($nextMonthItems, static fn (array $a, array $b): int => strcmp((string) $a['next_action_date'], (string) $b['next_action_date']));
        $nextMonth = array_map(function (array $row): array {
            $unitCode = is_string($row['owner_unit_code'] ?? null) ? $row['owner_unit_code'] : null;

            return [
                'document_id' => $row['document_id'],
                'title' => $row['title'],
                'law_type' => $row['law_type'],
                'unit_name' => $unitCode !== null ? ($this->units->find($unitCode)['name'] ?? $unitCode) : 'ไม่ระบุหน่วยงาน',
                'next_action_date' => $row['next_action_date'],
                'next_action_label' => $row['next_action_label'],
                'status' => $row['status'],
                'responsible_name' => $row['primary']['name'] ?? '',
            ];
        }, $nextMonthItems);

        $today = $this->today();
        $trendRange = $this->trendRange($request);
        $dueSoon = count(array_filter($records, function (array $row) use ($today): bool {
            if ($row['closed'] || $row['due_date'] === null) {
                return false;
            }
            $days = $this->daysUntil($row['due_date']);

            return $days !== null && $days >= 0 && $days <= 30;
        }));

        $complianceBase = $onTime + $late + $overdueCount;

        return [
            'as_of' => $today->toDateString(),
            'as_of_label' => $this->formatThai($today->toDateString()),
            'next_month_label' => $this->nextMonthLabel(),
            'trend_range' => [
                'from' => $trendRange[0]->format('Y-m'),
                'to' => $trendRange[1]->format('Y-m'),
                'max_to' => $today->copy()->startOfMonth()->format('Y-m'),
            ],
            'kpis' => [
                'tracked' => count($tracked),
                'overdue' => $overdueCount,
                'on_time' => $onTime,
                'late' => $late,
                'compliance_rate' => $complianceBase === 0 ? null : round($onTime / $complianceBase * 100, 1),
                'next_month_count' => count($nextMonth),
                'due_within_30_days' => $dueSoon,
            ],
            'compliance_trend' => $this->complianceTrend($records, $trendRange),
            'overdue_by_age' => array_map(static fn (array $bucket): array => [
                'key' => $bucket['key'],
                'label' => $bucket['label'],
                'count' => $overdueAgeCounts[$bucket['key']],
            ], self::OVERDUE_AGE_BUCKETS),
            'by_status' => array_merge($this->countByStatus($records), [[
                'key' => 'untracked',
                'label' => 'ยังไม่เริ่มติดตาม',
                'count' => count($records) - count($tracked),
            ]]),
            'by_unit' => array_values($byUnit),
            'overdue_items' => array_slice($overdueItems, 0, 10),
            'next_month' => $nextMonth,
        ];
    }

    /**
     * Parses and clamps the optional `trend_from`/`trend_to` query params
     * (YYYY-MM) for a custom compliance-trend window. Falls back to the
     * default trailing-12-months window when absent or invalid.
     *
     * @return array{0: \Illuminate\Support\Carbon, 1: \Illuminate\Support\Carbon}
     */
    private function trendRange(?\Illuminate\Http\Request $request): array
    {
        $defaultEnd = $this->today()->copy()->startOfMonth();
        $defaultStart = $defaultEnd->copy()->subMonthsNoOverflow(11);

        $fromRaw = $request?->query('trend_from');
        $toRaw = $request?->query('trend_to');
        if (! is_string($fromRaw) || ! is_string($toRaw)) {
            return [$defaultStart, $defaultEnd];
        }

        try {
            $from = Carbon::createFromFormat('Y-m', $fromRaw)?->startOfMonth();
            $to = Carbon::createFromFormat('Y-m', $toRaw)?->startOfMonth();
        } catch (\Exception) {
            return [$defaultStart, $defaultEnd];
        }

        if ($from === null || $to === null || $from->greaterThan($to)) {
            return [$defaultStart, $defaultEnd];
        }

        if ($to->greaterThan($defaultEnd)) {
            $to = $defaultEnd->copy();
        }
        if ($from->diffInMonths($to) + 1 > self::TREND_MAX_MONTHS) {
            $from = $to->copy()->subMonthsNoOverflow(self::TREND_MAX_MONTHS - 1);
        }

        return [$from, $to];
    }

    /**
     * @param  array<int, array<string, mixed>>  $tracked
     * @param  array{0: \Illuminate\Support\Carbon, 1: \Illuminate\Support\Carbon}|null  $range
     * @return array<int, array{month: string, label: string, on_time: int, late: int, overdue: int, rate: ?float}>
     */
    private function complianceTrend(array $tracked, ?array $range = null): array
    {
        $months = [];
        [$start, $end] = $range ?? [$this->today()->copy()->startOfMonth()->subMonthsNoOverflow(11), $this->today()->copy()->startOfMonth()];
        $cursor = $start->copy();
        while ($cursor->lessThanOrEqualTo($end)) {
            $key = $cursor->format('Y-m');
            $months[$key] = [
                'month' => $key,
                'label' => (self::MONTHS[(int) $cursor->format('n')] ?? $cursor->format('n')).' '.($cursor->year + 543),
                'on_time' => 0,
                'late' => 0,
                'overdue' => 0,
            ];
            $cursor->addMonthNoOverflow();
        }

        foreach ($tracked as $row) {
            $result = $this->publicationResult($row);
            if ($result !== null) {
                $completedOn = null;
                foreach ($row['steps'] as $step) {
                    if ($step['key'] === 'published') {
                        $completedOn = $step['completed_on'];
                        break;
                    }
                }
                $monthKey = $completedOn !== null ? substr($completedOn, 0, 7) : null;
                if ($monthKey !== null && isset($months[$monthKey])) {
                    $months[$monthKey][$result === 'on_time' ? 'on_time' : 'late']++;
                }
            } elseif ($row['overdue'] && $row['due_date'] !== null) {
                $monthKey = substr($row['due_date'], 0, 7);
                if (isset($months[$monthKey])) {
                    $months[$monthKey]['overdue']++;
                }
            }
        }

        return array_values(array_map(static function (array $row): array {
            $base = $row['on_time'] + $row['late'] + $row['overdue'];
            $row['rate'] = $base === 0 ? null : round($row['on_time'] / $base * 100, 1);

            return $row;
        }, $months));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function update(string $documentId, array $payload): array
    {
        if ($this->blob->read('review', $documentId) === null) {
            throw new RuntimeException('Review document not found.');
        }

        $this->blob->withLock('review', $documentId, function (array &$doc) use ($payload): void {
            $existing = is_array($doc['oversight'] ?? null) ? $doc['oversight'] : [];
            $doc['oversight'] = $this->storedFromPayload($payload, $existing);
        });

        $fresh = $this->blob->read('review', $documentId);

        return $this->publicItem($this->present($documentId, is_array($fresh) ? $fresh : []));
    }

    public const CHANNEL_DEADLINE = 'deadline';

    public const CHANNEL_PROCLAMATION = 'proclamation';

    /**
     * @return array<int, array{key: string, label: string}>
     */
    public function mailChannels(): array
    {
        return [
            ['key' => self::CHANNEL_DEADLINE, 'label' => 'ใกล้ครบกำหนด'],
            ['key' => self::CHANNEL_PROCLAMATION, 'label' => 'ออกประกาศใหม่'],
        ];
    }

    /**
     * @return array{subject: string, body: string, link_label: string, reminder_days: array<int, int>, channel: string}
     */
    public function mailTemplate(string $channel = self::CHANNEL_DEADLINE): array
    {
        $channel = $this->normalizeChannel($channel);
        $defaults = $this->defaultMailTemplate($channel);
        $block = $this->storedChannelBlock($this->mailSettings(), $channel);

        return [
            'subject' => $this->storedMailText($block['subject'] ?? null, $defaults['subject'], 180),
            'body' => $this->storedMailText($block['body'] ?? null, $defaults['body'], 4000),
            'link_label' => $this->storedMailText($block['link_label'] ?? null, $defaults['link_label'], 120),
            'reminder_days' => $this->reminderDays(),
            'channel' => $channel,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{reminder_days: array<int, int>, deadline: array{subject: string, body: string, link_label: string, reminder_days: array<int, int>, channel: string}, proclamation: array{subject: string, body: string, link_label: string, reminder_days: array<int, int>, channel: string}}
     */
    public function saveMailTemplate(array $payload): array
    {
        $existing = $this->mailSettings();
        $days = array_key_exists('reminder_days', $payload)
            ? $this->normalizeReminderDays($payload['reminder_days'])
            : $this->normalizeReminderDays($existing['reminder_days'] ?? null);
        if ($days === []) {
            $days = $this->defaultReminderDays();
        }

        $deadline = $this->resolveChannelSave($payload, self::CHANNEL_DEADLINE);
        $proclamation = $this->resolveChannelSave($payload, self::CHANNEL_PROCLAMATION);

        $template = [
            'reminder_days' => $days,
            'deadline' => $deadline,
            'proclamation' => $proclamation,
        ];
        $this->blob->write('settings', 'oversight-mail', $template);

        return [
            'reminder_days' => $days,
            'deadline' => $deadline + ['reminder_days' => $days, 'channel' => self::CHANNEL_DEADLINE],
            'proclamation' => $proclamation + ['reminder_days' => $days, 'channel' => self::CHANNEL_PROCLAMATION],
        ];
    }

    /**
     * @return array{subject: string, body: string, link_label: string, reminder_days: array<int, int>, channel: string}
     */
    public function defaultMailTemplate(string $channel = self::CHANNEL_DEADLINE): array
    {
        $channel = $this->normalizeChannel($channel);
        if ($channel === self::CHANNEL_PROCLAMATION) {
            return [
                'subject' => $this->configMail('mail_proclamation_subject', 'แจ้งเตือนต้องออกประกาศตามกฎหมาย   เหลือ {days} วัน'),
                'body' => $this->configMail(
                    'mail_proclamation_body',
                    "เรียนผู้รับผิดชอบ\n\nกฎหมาย {title} ใกล้ถึงกำหนดต้องออกประกาศฉบับใหม่\n\n{deadlines}\n\nกรุณาเข้าตรวจสอบสถานะและวันแล้วเสร็จได้ที่ {link}",
                ),
                'link_label' => $this->configMail('mail_proclamation_link_label', 'ระบบติดตามการกำกับดูแล'),
                'reminder_days' => $this->defaultReminderDays(),
                'channel' => self::CHANNEL_PROCLAMATION,
            ];
        }

        return [
            'subject' => $this->configMail('mail_subject', 'แจ้งเตือนกำหนดดำเนินการกฎหมาย   เหลือ {days} วัน'),
            'body' => $this->configMail(
                'mail_body',
                "เรียนผู้รับผิดชอบ\n\nกฎหมาย {title} ใกล้ถึงกำหนดดำเนินการ\n\n{deadlines}\n\nกรุณาเข้าตรวจสอบสถานะและวันแล้วเสร็จได้ที่ {link}",
            ),
            'link_label' => $this->configMail('mail_link_label', 'ระบบติดตามการกำกับดูแล'),
            'reminder_days' => $this->defaultReminderDays(),
            'channel' => self::CHANNEL_DEADLINE,
        ];
    }

    /**
     * Tracked laws that can receive a reminder, including ones that are not due today.
     * One catalog row per document+channel (deadline vs proclamation).
     *
     * @return array<int, array{document_id: string, title: string, emails: array<int, string>, channel: string, due_now: bool, already_sent: bool, hits: array<int, array<string, mixed>>}>
     */
    public function reminderCatalog(?\Illuminate\Http\Request $request = null): array
    {
        $offsets = $this->reminderDays();
        $items = [];

        foreach ($this->records($request) as $record) {
            if (! $record['tracked'] || $record['closed']) {
                continue;
            }

            $emails = $this->emails($record);
            if ($emails === []) {
                continue;
            }

            $allHits = $this->deadlineHits($record);
            if ($allHits === []) {
                continue;
            }

            $sent = is_array($record['reminders_sent'] ?? null) ? $record['reminders_sent'] : [];
            foreach ([self::CHANNEL_DEADLINE, self::CHANNEL_PROCLAMATION] as $channel) {
                $channelHits = array_values(array_filter(
                    $allHits,
                    fn (array $hit): bool => $this->channelForKind((string) ($hit['kind'] ?? '')) === $channel,
                ));
                if ($channelHits === []) {
                    continue;
                }

                $offsetHits = [];
                $unsentOffset = [];
                foreach ($channelHits as $hit) {
                    if (! in_array($hit['days_left'], $offsets, true)) {
                        continue;
                    }
                    $offsetHits[] = $hit;
                    if (! isset($sent[$hit['sent_key']])) {
                        $unsentOffset[] = $hit;
                    }
                }

                $dueNow = $unsentOffset !== [];
                $items[] = [
                    'document_id' => $record['document_id'],
                    'title' => $record['title'],
                    'emails' => $emails,
                    'channel' => $channel,
                    'due_now' => $dueNow,
                    'already_sent' => $offsetHits !== [] && ! $dueNow,
                    'hits' => $dueNow ? $unsentOffset : ($offsetHits !== [] ? $offsetHits : $channelHits),
                ];
            }
        }

        usort($items, static function (array $a, array $b): int {
            $daysA = (int) ($a['hits'][0]['days_left'] ?? 9999);
            $daysB = (int) ($b['hits'][0]['days_left'] ?? 9999);

            return [$b['due_now'] ? 1 : 0, $daysA, $a['channel'], $a['title']]
                <=> [$a['due_now'] ? 1 : 0, $daysB, $b['channel'], $b['title']];
        });

        return $items;
    }

    /**
     * Documents with a deadline landing on a reminder offset that has not been sent.
     *
     * @return array<int, array{document_id: string, title: string, emails: array<int, string>, channel: string, hits: array<int, array<string, mixed>>}>
     */
    public function pendingReminders(): array
    {
        $batches = [];
        foreach ($this->reminderCatalog() as $item) {
            if (! $item['due_now']) {
                continue;
            }
            $batches[] = [
                'document_id' => $item['document_id'],
                'title' => $item['title'],
                'emails' => $item['emails'],
                'channel' => $item['channel'],
                'hits' => $item['hits'],
            ];
        }

        return $batches;
    }

    /**
     * @return array<int, array{document_id: string, title: string, emails: array<int, string>, channel: string, hits: array<int, array<string, mixed>>}>
     */
    public function manualBatches(string $documentId): array
    {
        if ($this->blob->read('review', $documentId) === null) {
            throw new RuntimeException('ไม่พบเอกสาร', 404);
        }

        $batches = [];
        foreach ($this->reminderCatalog() as $item) {
            if ($item['document_id'] !== $documentId) {
                continue;
            }
            $batches[] = [
                'document_id' => $item['document_id'],
                'title' => $item['title'],
                'emails' => $item['emails'],
                'channel' => $item['channel'],
                'hits' => $item['hits'],
            ];
        }
        if ($batches !== []) {
            return $batches;
        }

        foreach ($this->records() as $record) {
            if ($record['document_id'] !== $documentId) {
                continue;
            }
            if (! $record['tracked']) {
                throw new RuntimeException('กฎหมายนี้ยังไม่ได้ติดตาม', 422);
            }
            if ($record['closed']) {
                throw new RuntimeException('กฎหมายนี้ปิดงานแล้ว จึงไม่ส่งแจ้งเตือน', 422);
            }
            if ($this->emails($record) === []) {
                throw new RuntimeException('ยังไม่มีอีเมลผู้รับผิดชอบ', 422);
            }

            throw new RuntimeException('ไม่มีกำหนดที่ยังเปิดอยู่', 422);
        }

        throw new RuntimeException('ไม่พบเอกสาร', 404);
    }

    /**
     * @deprecated Use manualBatches()
     *
     * @return array{document_id: string, title: string, emails: array<int, string>, channel: string, hits: array<int, array<string, mixed>>}
     */
    public function manualBatch(string $documentId): array
    {
        return $this->manualBatches($documentId)[0];
    }

    public function markSent(string $documentId, string $key): void
    {
        if ($this->blob->read('review', $documentId) === null) {
            return;
        }

        $this->blob->withLock('review', $documentId, function (array &$doc) use ($key): void {
            $oversight = is_array($doc['oversight'] ?? null) ? $doc['oversight'] : [];
            $sent = is_array($oversight['reminders_sent'] ?? null) ? $oversight['reminders_sent'] : [];
            $sent[$key] = now()->toIso8601String();
            $oversight['reminders_sent'] = $sent;
            $doc['oversight'] = $oversight;
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function records(?\Illuminate\Http\Request $request = null): array
    {
        $rows = [];
        foreach ($this->blob->allStatuses() as $status) {
            if ($request !== null && ! app(\App\Services\Auth\DocumentAccess::class)->adminScope($request, $status)) {
                continue;
            }
            $documentId = (string) ($status['document_id'] ?? '');
            if ($documentId === '') {
                continue;
            }

            $review = $this->blob->read('review', $documentId);
            if (! is_array($review)) {
                continue;
            }

            if ($request !== null) $review = app(\App\Services\Auth\DocumentAccess::class)->sanitizeReferences($request, $review);
            $rows[] = $this->present($documentId, $review) + ['owner_unit_code' => $status['owner_unit_code'] ?? null];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $review
     * @return array<string, mixed>
     */
    private function present(string $documentId, array $review): array
    {
        $meta = is_array($review['law_meta'] ?? null) ? $review['law_meta'] : [];
        $tracked = is_array($review['oversight'] ?? null);
        $stored = $tracked ? $review['oversight'] : [];
        $options = $this->statusOptions();
        $labels = array_column($options, 'label');
        $status = $tracked && in_array($stored['status'] ?? '', $labels, true)
            ? (string) $stored['status']
            : null;
        $closed = $status !== null && in_array($status, $this->closedStatuses(), true);

        $storedSteps = [];
        foreach (is_array($stored['steps'] ?? null) ? $stored['steps'] : [] as $step) {
            if (is_array($step) && isset($step['key'])) {
                $storedSteps[(string) $step['key']] = $step;
            }
        }

        $steps = [];
        foreach ($options as $option) {
            $incoming = $storedSteps[$option['key']] ?? [];
            $steps[] = [
                'key' => $option['key'],
                'label' => $option['label'],
                'due_date' => $this->dateOrNull($incoming['due_date'] ?? null),
                'completed_on' => $this->dateOrNull($incoming['completed_on'] ?? null),
            ];
        }

        $publishDue = $tracked ? $this->dateOrNull($stored['publish_due_date'] ?? null) : null;
        $proclamationDeadlines = $this->proclamationDeadlines($documentId, $review);
        $dueDates = $this->summarizeDueDates($proclamationDeadlines);
        $effectiveDate = $this->dateOrNull($meta['effective_date'] ?? null);
        $isDraft = $this->enforcementStatuses->isDraft($meta['status'] ?? null);
        if ($isDraft && $effectiveDate !== null) {
            $dueDates[] = [
                'date' => $effectiveDate,
                'label' => 'วันที่มีผลบังคับใช้ (ยังเป็นร่าง)',
                'display_date' => $this->formatThai($effectiveDate),
            ];
            usort($dueDates, static fn (array $a, array $b): int => strcmp($a['date'], $b['date']));
        }
        $dueDate = $dueDates[0]['date'] ?? null;
        $dueLabel = $dueDates[0]['label'] ?? null;
        $daysLeft = $dueDate === null ? null : $this->daysUntil($dueDate);
        [$nextStart, $nextEnd] = $this->nextMonthRange();

        $actions = [];
        if (! $closed) {
            foreach ($dueDates as $entry) {
                $dueOn = $this->parseDate($entry['date'] ?? null);
                if ($dueOn !== null && $dueOn->betweenIncluded($nextStart, $nextEnd)) {
                    $actions[] = [
                        'date' => $dueOn->toDateString(),
                        'label' => (string) ($entry['label'] ?? 'วันต้องทำภายใน'),
                    ];
                }
            }
            usort($actions, static fn (array $a, array $b): int => strcmp($a['date'], $b['date']));
        }

        $title = trim((string) ($meta['title'] ?? ''));
        if ($title === '') {
            $title = trim((string) ($review['source_file'] ?? '')) ?: $documentId;
        }

        $agencies = is_array($meta['agencies'] ?? null) ? array_values(array_filter($meta['agencies'], 'is_string')) : [];

        return [
            'document_id' => $documentId,
            'title' => $title,
            'law_type' => trim((string) ($meta['law_type'] ?? '')),
            'agencies' => $agencies,
            'tracked' => $tracked,
            'status' => $status,
            'closed' => $closed,
            'publish_due_date' => $publishDue,
            'effective_date' => $effectiveDate,
            'is_draft' => $isDraft,
            'due_date' => $dueDate,
            'due_label' => $dueLabel,
            'due_dates' => $dueDates,
            'days_left' => $daysLeft,
            'overdue' => ! $closed && $daysLeft !== null && $daysLeft < 0,
            'in_next_month' => $actions !== [],
            'next_action_date' => $actions[0]['date'] ?? null,
            'next_action_label' => $actions[0]['label'] ?? null,
            'primary' => $this->contact($stored['primary'] ?? []),
            'backup' => $this->contact($stored['backup'] ?? []),
            'steps' => $steps,
            'reminders_sent' => is_array($stored['reminders_sent'] ?? null) ? $stored['reminders_sent'] : [],
            'proclamation_deadlines' => $proclamationDeadlines,
        ];
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function publicItem(array $record): array
    {
        unset($record['reminders_sent'], $record['proclamation_deadlines']);

        return $record;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $existing
     * @return array<string, mixed>
     */
    private function storedFromPayload(array $payload, array $existing): array
    {
        $storedSteps = [];
        foreach (is_array($existing['steps'] ?? null) ? $existing['steps'] : [] as $step) {
            if (is_array($step) && isset($step['key'])) {
                $storedSteps[(string) $step['key']] = $step;
            }
        }

        $steps = [];
        foreach ($this->statusOptions() as $option) {
            $incoming = $storedSteps[$option['key']] ?? [];
            $steps[] = [
                'key' => $option['key'],
                'due_date' => $this->dateOrNull($incoming['due_date'] ?? null),
                'completed_on' => $this->dateOrNull($incoming['completed_on'] ?? null),
            ];
        }

        $status = is_string($existing['status'] ?? null) ? (string) $existing['status'] : '';

        return [
            'status' => $status,
            'publish_due_date' => $this->dateOrNull($existing['publish_due_date'] ?? null),
            'steps' => $steps,
            'primary' => $this->contact($payload['primary'] ?? []),
            'backup' => $this->contact($payload['backup'] ?? []),
            'reminders_sent' => is_array($existing['reminders_sent'] ?? null) ? $existing['reminders_sent'] : [],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $proclamationDeadlines
     * @return array<int, array{date: string, label: string, display_date: string}>
     */
    private function summarizeDueDates(array $proclamationDeadlines): array
    {
        $dueDates = [];
        foreach ($proclamationDeadlines as $item) {
            if (! is_array($item)) {
                continue;
            }
            $date = $this->dateOrNull($item['date'] ?? null);
            if ($date === null) {
                continue;
            }
            $title = trim((string) ($item['title'] ?? ''));
            $scope = (string) ($item['scope'] ?? 'whole');
            $sections = is_array($item['sections'] ?? null) ? implode(', ', $item['sections']) : '';
            $prefix = $scope === 'sections'
                ? 'ออกประกาศฉบับใหม่บางข้อ'.($sections !== '' ? ' ('.$sections.')' : '')
                : 'ออกประกาศฉบับใหม่ทั้งฉบับ';
            $dueDates[] = [
                'date' => $date,
                'label' => $title !== '' ? $prefix.': '.$title : $prefix,
                'display_date' => $this->formatThai($date),
            ];
        }

        usort($dueDates, static fn (array $a, array $b): int => strcmp($a['date'], $b['date']));

        return $dueDates;
    }

    /**
     * @param  array<int, array<string, mixed>>  $tracked
     * @return array<int, array{key: string, label: string, count: int}>
     */
    private function countByStatus(array $tracked): array
    {
        $buckets = [];
        foreach ($this->statusOptions() as $option) {
            $buckets[] = [
                'key' => $option['key'],
                'label' => $option['label'],
                'count' => count(array_filter(
                    $tracked,
                    static fn (array $row): bool => $row['status'] === $option['label'],
                )),
            ];
        }

        return $buckets;
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function sortItems(array $items): array
    {
        usort($items, static function (array $a, array $b): int {
            $dueA = $a['due_date'] ?: '9999-99-99';
            $dueB = $b['due_date'] ?: '9999-99-99';

            return [$b['overdue'] ? 1 : 0, $dueA, $a['title']]
                <=> [$a['overdue'] ? 1 : 0, $dueB, $b['title']];
        });

        return $items;
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function publicationResult(array $record): ?string
    {
        if ($record['status'] !== $this->publishedStatus() || $record['publish_due_date'] === null) {
            return null;
        }

        $completedOn = null;
        foreach ($record['steps'] as $step) {
            if ($step['key'] === 'published') {
                $completedOn = $step['completed_on'];
                break;
            }
        }

        if ($completedOn === null) {
            return null;
        }

        return $completedOn <= $record['publish_due_date'] ? 'on_time' : 'late';
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<int, array{kind: string, label: string, date: string, display_date: string, days_left: int, sent_key: string}>
     */
    private function deadlineHits(array $record): array
    {
        $hits = [];
        foreach ($this->openDeadlines($record) as $deadline) {
            $days = $this->daysUntil($deadline['date']);
            if ($days === null) {
                continue;
            }
            $hits[] = [
                'kind' => (string) $deadline['kind'],
                'label' => $deadline['label'],
                'date' => $deadline['date'],
                'display_date' => $this->formatThai($deadline['date']),
                'days_left' => $days,
                'sent_key' => $deadline['kind'].':'.$deadline['key'].':'.$deadline['date'].':'.$days,
            ];
        }

        return $hits;
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<int, array{kind: string, key: string, label: string, date: string}>
     */
    private function openDeadlines(array $record): array
    {
        $deadlines = [];

        if (! empty($record['is_draft'])) {
            $effectiveDate = $this->dateOrNull($record['effective_date'] ?? null);
            if ($effectiveDate !== null) {
                $deadlines[] = [
                    'kind' => 'effective',
                    'key' => 'effective',
                    'label' => 'วันที่มีผลบังคับใช้',
                    'date' => $effectiveDate,
                ];
            }
        }

        foreach (is_array($record['proclamation_deadlines'] ?? null) ? $record['proclamation_deadlines'] : [] as $item) {
            if (! is_array($item)) {
                continue;
            }
            $date = $this->dateOrNull($item['date'] ?? null);
            if ($date === null) {
                continue;
            }
            $title = trim((string) ($item['title'] ?? ''));
            $scope = (string) ($item['scope'] ?? 'whole');
            $sections = is_array($item['sections'] ?? null) ? implode(', ', $item['sections']) : '';
            $prefix = $scope === 'sections'
                ? 'ออกประกาศฉบับใหม่บางข้อ'.($sections !== '' ? ' ('.$sections.')' : '')
                : 'ออกประกาศฉบับใหม่ทั้งฉบับ';
            $deadlines[] = [
                'kind' => 'proclamation',
                'key' => (string) ($item['id'] ?? $date),
                'label' => $title !== '' ? $prefix.': '.$title : $prefix,
                'date' => $date,
            ];
        }

        return $deadlines;
    }

    /**
     * @param  array<string, mixed>  $review
     * @return array<int, array{id: string, title: string, date: string, scope: string, sections: array<int, string>}>
     */
    private function proclamationDeadlines(string $documentId, array $review): array
    {
        $items = [];
        foreach (is_array($review['relations'] ?? null) ? $review['relations'] : [] as $relation) {
            if (! is_array($relation) || empty($relation['requires_new_proclamation'])) {
                continue;
            }
            $date = $this->dateOrNull($relation['proclamation_due_date'] ?? null);
            if ($date === null || $this->proclamationFulfilled($documentId, $relation)) {
                continue;
            }
            $id = trim((string) ($relation['id'] ?? ''));
            $scope = ($relation['proclamation_scope'] ?? '') === 'sections' ? 'sections' : 'whole';
            $sections = [];
            foreach (is_array($relation['proclamation_sections'] ?? null) ? $relation['proclamation_sections'] : [] as $section) {
                $text = trim((string) $section);
                if ($text !== '') {
                    $sections[] = $text;
                }
            }
            $items[] = [
                'id' => $id !== '' ? $id : $date,
                'title' => trim((string) ($relation['target_title'] ?? '')),
                'date' => $date,
                'scope' => $scope,
                'sections' => $sections,
            ];
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $relation
     */
    private function proclamationFulfilled(string $documentId, array $relation): bool
    {
        if ($this->dateOrNull($relation['proclamation_issued_on'] ?? null) !== null) {
            return true;
        }

        $scope = ($relation['proclamation_scope'] ?? '') === 'sections' ? 'sections' : 'whole';
        $needed = [];
        foreach (is_array($relation['proclamation_sections'] ?? null) ? $relation['proclamation_sections'] : [] as $section) {
            $text = trim((string) $section);
            if ($text !== '') {
                $needed[$text] = $text;
            }
        }
        $covered = [];
        foreach ($this->issuedFollowUps()[$documentId] ?? [] as $followUp) {
            if ($scope === 'whole') {
                return true;
            }
            foreach ($followUp['sections'] as $section) {
                $covered[$section] = $section;
            }
        }

        return $scope === 'sections' && $needed !== [] && array_diff($needed, $covered) === [];
    }

    /**
     * Laws already in force that cite this document, keyed by the cited document id.
     *
     * @return array<string, array<int, array{sections: array<int, string>}>>
     */
    private function issuedFollowUps(): array
    {
        if ($this->issuedFollowUpIndex !== null) {
            return $this->issuedFollowUpIndex;
        }

        $index = [];
        foreach ($this->blob->allStatuses() as $status) {
            $id = trim((string) ($status['document_id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $review = $this->blob->read('review', $id);
            if (! is_array($review)) {
                continue;
            }
            $meta = is_array($review['law_meta'] ?? null) ? $review['law_meta'] : [];
            if (! $this->lawIsInForce($meta['status'] ?? null)) {
                continue;
            }

            $parents = [];
            foreach (['parent_document_ids'] as $key) {
                foreach (is_array($meta[$key] ?? null) ? $meta[$key] : [] as $parent) {
                    $parent = trim((string) $parent);
                    if ($parent !== '') {
                        $parents[$parent] = $parent;
                    }
                }
            }
            $legacyParent = trim((string) ($meta['parent_document_id'] ?? ''));
            if ($legacyParent !== '') {
                $parents[$legacyParent] = $legacyParent;
            }

            $sectionsByParent = [];
            foreach (is_array($review['relations'] ?? null) ? $review['relations'] : [] as $relation) {
                if (! is_array($relation)) {
                    continue;
                }
                $target = trim((string) ($relation['target_document_id'] ?? ''));
                if ($target === '') {
                    continue;
                }
                $parents[$target] = $target;
                foreach (['target_section', 'target_block_id'] as $field) {
                    $section = trim((string) ($relation[$field] ?? ''));
                    if ($section !== '') {
                        $sectionsByParent[$target][$section] = $section;
                    }
                }
            }

            foreach ($parents as $parent) {
                if ($parent === $id) {
                    continue;
                }
                $index[$parent][] = [
                    'sections' => array_values($sectionsByParent[$parent] ?? []),
                ];
            }
        }

        $this->issuedFollowUpIndex = $index;

        return $index;
    }

    private function lawIsInForce(mixed $status): bool
    {
        $role = app(\App\Services\MasterData\EnforcementStatuses::class)->roleOf($status);
        if ($role !== null) {
            return $role === 'in_force';
        }

        $normalized = mb_strtolower(trim((string) $status), 'UTF-8');
        if ($normalized === '') {
            return false;
        }
        foreach (['ยกเลิก', 'สิ้นผล', 'หมดอายุ', 'repeal', 'cancel', 'expired'] as $inactive) {
            if (str_contains($normalized, $inactive)) {
                return false;
            }
        }

        return in_array($normalized, ['มีผลบังคับใช้', 'ใช้งาน', 'active', 'published'], true)
            || str_contains($normalized, 'เผยแพร่');
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<int, string>
     */
    private function emails(array $record): array
    {
        $list = [];
        foreach (['primary', 'backup'] as $role) {
            $email = strtolower(trim((string) ($record[$role]['email'] ?? '')));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $list[$email] = $email;
            }
        }

        return array_values($list);
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function nextMonthRange(): array
    {
        $start = $this->today()->addMonthNoOverflow()->startOfMonth();
        $end = $start->copy()->endOfMonth()->startOfDay();

        return [$start, $end];
    }

    private function nextMonthLabel(): string
    {
        [$start] = $this->nextMonthRange();

        return (self::MONTHS[$start->month] ?? '').' '.($start->year + 543);
    }

    private function daysUntil(?string $value): ?int
    {
        $due = $this->parseDate($value);
        if ($due === null) {
            return null;
        }

        $today = $this->today();
        $days = (int) $today->diff($due)->days;

        return $due->lessThan($today) ? -$days : $days;
    }

    private function parseDate(mixed $value): ?Carbon
    {
        $iso = $this->dateOrNull($value);
        if ($iso === null) {
            return null;
        }

        $date = Carbon::createFromFormat('Y-m-d', $iso, $this->timezone());
        if ($date === false || $date->format('Y-m-d') !== $iso) {
            return null;
        }

        return $date->startOfDay();
    }

    private function dateOrNull(mixed $value): ?string
    {
        $text = trim((string) $value);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $text)) {
            return null;
        }

        return $text;
    }

    private function formatThai(string $iso): string
    {
        $date = $this->parseDate($iso);
        if ($date === null) {
            return $iso;
        }

        return sprintf('%02d/%02d/%d', $date->day, $date->month, $date->year + 543);
    }

    /**
     * @return array{name: string, email: string}
     */
    private function contact(mixed $input): array
    {
        $input = is_array($input) ? $input : [];

        return [
            'name' => trim((string) ($input['name'] ?? '')),
            'email' => strtolower(trim((string) ($input['email'] ?? ''))),
        ];
    }

    private function today(): Carbon
    {
        return Carbon::now($this->timezone())->startOfDay();
    }

    private function timezone(): string
    {
        $zone = config('oversight.timezone');

        return is_string($zone) && $zone !== '' ? $zone : 'Asia/Bangkok';
    }

    private function storedMailText(mixed $value, string $fallback, int $limit): string
    {
        if (! is_string($value) || trim($value) === '') {
            return $fallback;
        }

        return mb_substr(str_replace("\r\n", "\n", trim($value)), 0, $limit);
    }

    private function cleanMailLine(mixed $value, int $limit): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');

        return mb_substr($text, 0, $limit);
    }

    private function cleanMailBody(mixed $value, int $limit): string
    {
        $text = str_replace("\r\n", "\n", trim((string) $value));

        return mb_substr($text, 0, $limit);
    }

    private function configMail(string $key, string $fallback): string
    {
        $value = config('oversight.'.$key);
        if (! is_string($value) || trim($value) === '') {
            return $fallback;
        }

        return str_replace("\r\n", "\n", trim($value));
    }

    /** @return array<int, int> */
    public function reminderDays(): array
    {
        $stored = $this->normalizeReminderDays($this->mailSettings()['reminder_days'] ?? null);

        return $stored !== [] ? $stored : $this->defaultReminderDays();
    }

    /**
     * @return array<string, mixed>
     */
    private function mailSettings(): array
    {
        $stored = $this->blob->read('settings', 'oversight-mail');

        return is_array($stored) ? $stored : [];
    }

    private function normalizeChannel(string $channel): string
    {
        return $channel === self::CHANNEL_PROCLAMATION
            ? self::CHANNEL_PROCLAMATION
            : self::CHANNEL_DEADLINE;
    }

    private function channelForKind(string $kind): string
    {
        return $kind === 'proclamation' ? self::CHANNEL_PROCLAMATION : self::CHANNEL_DEADLINE;
    }

    /**
     * @param  array<string, mixed>  $stored
     * @return array{subject?: string, body?: string, link_label?: string}
     */
    private function storedChannelBlock(array $stored, string $channel): array
    {
        $channel = $this->normalizeChannel($channel);
        $nested = $stored[$channel] ?? null;
        if (is_array($nested)) {
            return $nested;
        }

        // Legacy flat template applies only to the deadline channel.
        if ($channel === self::CHANNEL_DEADLINE
            && (isset($stored['subject']) || isset($stored['body']) || isset($stored['link_label']))) {
            return [
                'subject' => $stored['subject'] ?? null,
                'body' => $stored['body'] ?? null,
                'link_label' => $stored['link_label'] ?? null,
            ];
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{subject: string, body: string, link_label: string}
     */
    private function resolveChannelSave(array $payload, string $channel): array
    {
        $channel = $this->normalizeChannel($channel);
        $incoming = $payload[$channel] ?? null;

        // Legacy flat PUT updates the deadline template only.
        if (! is_array($incoming) && $channel === self::CHANNEL_DEADLINE
            && (array_key_exists('subject', $payload) || array_key_exists('body', $payload) || array_key_exists('link_label', $payload))) {
            $incoming = [
                'subject' => $payload['subject'] ?? '',
                'body' => $payload['body'] ?? '',
                'link_label' => $payload['link_label'] ?? '',
            ];
        }

        if (is_array($incoming)) {
            return [
                'subject' => $this->cleanMailLine($incoming['subject'] ?? '', 180),
                'body' => $this->cleanMailBody($incoming['body'] ?? '', 4000),
                'link_label' => $this->cleanMailLine($incoming['link_label'] ?? '', 120),
            ];
        }

        $current = $this->mailTemplate($channel);

        return [
            'subject' => $current['subject'],
            'body' => $current['body'],
            'link_label' => $current['link_label'],
        ];
    }

    /** @return array<int, int> */
    private function defaultReminderDays(): array
    {
        $days = $this->normalizeReminderDays(config('oversight.reminder_days'));

        return $days !== [] ? $days : [30, 14, 7];
    }

    /** @return array<int, int> */
    private function normalizeReminderDays(mixed $days): array
    {
        if (! is_array($days)) {
            return [];
        }

        $clean = [];
        foreach ($days as $day) {
            if (! is_numeric($day)) {
                continue;
            }
            $value = (int) $day;
            if ($value < 0 || $value > 365) {
                continue;
            }
            $clean[$value] = $value;
        }

        $clean = array_values($clean);
        rsort($clean);

        return $clean;
    }

    /** @return array<int, string> */
    private function closedStatuses(): array
    {
        $statuses = config('oversight.closed_statuses');

        return is_array($statuses) ? array_values(array_filter($statuses, 'is_string')) : [];
    }

    private function publishedStatus(): string
    {
        $status = config('oversight.published_status');

        return is_string($status) && $status !== '' ? $status : 'ประกาศแล้ว';
    }

    /**
     * @return array<int, array{key: string, label: string}>
     */
    private function statusOptions(): array
    {
        $options = config('oversight.statuses');
        if (! is_array($options)) {
            return [];
        }

        $normalized = [];
        foreach ($options as $option) {
            if (! is_array($option)) {
                continue;
            }
            $key = trim((string) ($option['key'] ?? ''));
            $label = trim((string) ($option['label'] ?? ''));
            if ($key === '' || $label === '') {
                continue;
            }
            $normalized[] = ['key' => $key, 'label' => $label];
        }

        return $normalized;
    }
}
