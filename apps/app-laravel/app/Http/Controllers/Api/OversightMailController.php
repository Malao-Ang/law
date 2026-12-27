<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SendOversightMailRequest;
use App\Http\Requests\UpdateOversightMailRequest;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\CurrentUser;
use App\Services\Auth\DocumentAccess;
use App\Services\OversightMailLogStore;
use App\Services\OversightReminderDispatcher;
use App\Services\OversightService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class OversightMailController extends Controller
{
    public function __construct(
        private readonly OversightService $oversight,
        private readonly OversightReminderDispatcher $mailer,
        private readonly OversightMailLogStore $logs,
        private readonly AuditLogger $audit,
    ) {}

    public function show(): JsonResponse
    {
        abort_if(app(CurrentUser::class)->user(request()) === null, 401, 'กรุณาเข้าสู่ระบบ');
        $items = $this->oversight->reminderCatalog(request());
        $deadline = $this->oversight->mailTemplate(OversightService::CHANNEL_DEADLINE);
        $proclamation = $this->oversight->mailTemplate(OversightService::CHANNEL_PROCLAMATION);

        return response()->json([
            'templates' => [
                'deadline' => $deadline,
                'proclamation' => $proclamation,
            ],
            /** @deprecated Prefer templates.deadline */
            'template' => $deadline,
            'defaults' => [
                'deadline' => $this->oversight->defaultMailTemplate(OversightService::CHANNEL_DEADLINE),
                'proclamation' => $this->oversight->defaultMailTemplate(OversightService::CHANNEL_PROCLAMATION),
            ],
            'channels' => $this->oversight->mailChannels(),
            'placeholders' => $this->placeholders(),
            'reminder_days' => $this->oversight->reminderDays(),
            'pending_count' => count(array_filter($items, static fn (array $item): bool => $item['due_now'])),
            'items' => $items,
        ]);
    }

    public function update(UpdateOversightMailRequest $request): JsonResponse
    {
        $current = app(CurrentUser::class);
        abort_unless($current->user($request)['is_super_admin'] ?? false, 403);
        $templates = $this->oversight->saveMailTemplate($request->validated());
        $this->audit->record(
            'update',
            'oversight',
            'mail-template',
            'แก้ไขข้อความอีเมลแจ้งเตือน',
            [
                'ใกล้ครบกำหนด: '.$templates['deadline']['subject'],
                'ออกประกาศใหม่: '.$templates['proclamation']['subject'],
                'แจ้งเตือนเมื่อเหลือ: '.implode(', ', $templates['reminder_days']).' วัน',
            ],
            'ข้อความอีเมลแจ้งเตือน',
        );

        return response()->json([
            'templates' => [
                'deadline' => $templates['deadline'],
                'proclamation' => $templates['proclamation'],
            ],
            'template' => $templates['deadline'],
            'reminder_days' => $templates['reminder_days'],
        ]);
    }

    public function send(SendOversightMailRequest $request): JsonResponse
    {
        abort_if(app(CurrentUser::class)->user($request) === null, 401, 'กรุณาเข้าสู่ระบบ');
        $documentId = $request->validated('document_id');
        $documentId = is_string($documentId) ? $documentId : '';

        try {
            if ($documentId !== '') {
                $access = app(DocumentAccess::class);
                $document = $access->readDocument($documentId);
                abort_if($document === null, 404);
                $access->authorize($request, 'edit', $document);
                $result = $this->mailer->sendDocument($documentId, $request);
                $this->audit->record(
                    'update',
                    'oversight',
                    $documentId,
                    'ส่งอีเมลแจ้งเตือนด้วยตนเอง',
                    ['ผู้รับ: '.implode(', ', $result['emails'])],
                    $result['title'],
                    $documentId,
                );

                return response()->json($result);
            }

            $result = $this->mailer->sendPending($request);
            $this->audit->record(
                'update',
                'oversight',
                'mail-send',
                'ส่งอีเมลแจ้งเตือนตามรอบด้วยตนเอง',
                ['ส่งสำเร็จ '.$result['sent'].' ฉบับ'],
                'อีเมลแจ้งเตือน',
            );

            return response()->json($result);
        } catch (RuntimeException $e) {
            $status = $e->getCode();
            if (! in_array($status, [404, 422], true)) {
                throw $e;
            }

            return response()->json(['message' => $e->getMessage()], $status);
        }
    }

    public function history(Request $request): JsonResponse
    {
        abort_if(app(CurrentUser::class)->user($request) === null, 401, 'กรุณาเข้าสู่ระบบ');
        $ids = [];
        foreach ($this->oversight->reminderCatalog($request) as $item) {
            $ids[$item['document_id']] = $item['document_id'];
        }
        foreach ($this->oversight->summary($request)['items'] as $item) {
            $id = (string) ($item['document_id'] ?? '');
            if ($id !== '') {
                $ids[$id] = $id;
            }
        }

        $actor = app(CurrentUser::class)->user($request);
        $scope = ($actor['is_super_admin'] ?? false) ? null : array_values($ids);

        return response()->json([
            'items' => $this->logs->recent(100, $scope),
        ]);
    }

    public function notice(string $documentId): JsonResponse
    {
        try {
            return response()->json($this->oversight->publicNotice($documentId));
        } catch (RuntimeException $e) {
            $status = $e->getCode();
            if (! in_array($status, [404, 422], true)) {
                throw $e;
            }

            return response()->json(['message' => $e->getMessage()], $status);
        }
    }

    /**
     * @return array<int, array{token: string, label: string, fields: string}>
     */
    private function placeholders(): array
    {
        return [
            ['token' => '{title}', 'label' => 'ชื่อกฎหมาย', 'fields' => 'หัวข้อและข้อความ'],
            ['token' => '{days}', 'label' => 'จำนวนวันที่เหลือ', 'fields' => 'หัวข้อและข้อความ'],
            ['token' => '{deadlines}', 'label' => 'รายการกำหนด', 'fields' => 'ข้อความ'],
            ['token' => '{link}', 'label' => 'ลิงก์ดูรายละเอียด', 'fields' => 'ข้อความ'],
        ];
    }
}
