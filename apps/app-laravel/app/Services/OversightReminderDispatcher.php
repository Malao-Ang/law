<?php

namespace App\Services;

use App\Mail\OversightReminderMail;
use App\Services\Auth\CurrentUser;
use App\Services\Auth\DocumentAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

final class OversightReminderDispatcher
{
    public function __construct(
        private readonly OversightService $oversight,
        private readonly OversightMailLogStore $logs,
    ) {}

    /**
     * Send every reminder that is due on a configured offset and has not been sent.
     *
     * @return array{sent: int, failed: array<int, array{document_id: string, title: string, message: string}>, delivered: array<int, array{document_id: string, title: string, emails: array<int, string>, channel: string}>}
     */
    public function sendPending(?Request $request = null): array
    {
        $sent = 0;
        $failed = [];
        $delivered = [];
        $trigger = $request === null ? 'auto' : 'manual';

        foreach ($this->oversight->pendingReminders() as $batch) {
            if ($request !== null) {
                $access = app(DocumentAccess::class);
                $document = $access->readDocument($batch['document_id']);
                if ($document === null || ! $access->adminScope($request, $document) || ! $access->allows($request, 'edit', $document)) {
                    continue;
                }
            }
            try {
                $this->deliver($batch);
            } catch (Throwable $e) {
                report($e);
                $failed[] = [
                    'document_id' => $batch['document_id'],
                    'title' => $batch['title'],
                    'message' => $e->getMessage(),
                ];
                $this->record($batch, $trigger, 'failed', $e->getMessage(), $request);

                continue;
            }

            $this->markBatch($batch);
            $this->record($batch, $trigger, 'sent', '', $request);
            $delivered[] = [
                'document_id' => $batch['document_id'],
                'title' => $batch['title'],
                'emails' => $batch['emails'],
                'channel' => (string) ($batch['channel'] ?? OversightService::CHANNEL_DEADLINE),
            ];
            $sent++;
        }

        return ['sent' => $sent, 'failed' => $failed, 'delivered' => $delivered];
    }

    /**
     * Send one law now, including laws that are not on a reminder day.
     * Sends one mail per channel that has open deadlines.
     *
     * @return array{sent: int, failed: array<int, array{document_id: string, title: string, message: string}>, delivered: array<int, array{document_id: string, title: string, emails: array<int, string>, channel: string}>, document_id: string, title: string, emails: array<int, string>}
     */
    public function sendDocument(string $documentId, ?Request $request = null): array
    {
        $batches = $this->oversight->manualBatches($documentId);
        $delivered = [];
        $emails = [];
        $title = '';

        foreach ($batches as $batch) {
            try {
                $this->deliver($batch);
            } catch (Throwable $e) {
                report($e);
                $this->record($batch, 'manual', 'failed', $e->getMessage(), $request);
                throw new RuntimeException('ส่งไม่สำเร็จ: '.$e->getMessage(), 422);
            }
            $this->markBatch($batch);
            $this->record($batch, 'manual', 'sent', '', $request);
            $delivered[] = [
                'document_id' => $batch['document_id'],
                'title' => $batch['title'],
                'emails' => $batch['emails'],
                'channel' => (string) ($batch['channel'] ?? OversightService::CHANNEL_DEADLINE),
            ];
            $title = $batch['title'];
            foreach ($batch['emails'] as $email) {
                $emails[$email] = $email;
            }
        }

        return [
            'sent' => count($delivered),
            'failed' => [],
            'delivered' => $delivered,
            'document_id' => $documentId,
            'title' => $title,
            'emails' => array_values($emails),
        ];
    }

    /**
     * @param  array{document_id: string, title: string, emails: array<int, string>, hits: array<int, array<string, mixed>>, channel?: string}  $batch
     */
    private function deliver(array $batch): void
    {
        $channel = (string) ($batch['channel'] ?? OversightService::CHANNEL_DEADLINE);
        $template = $this->oversight->mailTemplate($channel);
        Mail::to($batch['emails'])->send(new OversightReminderMail(
            $batch['title'],
            $batch['hits'],
            $this->oversight->noticeUrl($batch['document_id']),
            $template['subject'],
            $template['body'],
            $template['link_label'],
        ));
    }

    /**
     * @param  array{document_id: string, hits: array<int, array<string, mixed>>}  $batch
     */
    private function markBatch(array $batch): void
    {
        foreach ($batch['hits'] as $hit) {
            $keys = is_array($hit['sent_keys'] ?? null) ? $hit['sent_keys'] : [];
            if ($keys === [] && isset($hit['sent_key'])) {
                $keys = [(string) $hit['sent_key']];
            }
            foreach ($keys as $key) {
                if (is_string($key) && $key !== '') {
                    $this->oversight->markSent($batch['document_id'], $key);
                }
            }
        }
    }

    /**
     * @param  array{document_id: string, title: string, emails: array<int, string>, channel?: string}  $batch
     */
    private function record(array $batch, string $trigger, string $result, string $message, ?Request $request): void
    {
        $actorName = 'ระบบ';
        $actorUsername = '';
        if ($request !== null) {
            $user = app(CurrentUser::class)->user($request);
            $actorName = trim((string) ($user['name'] ?? '')) ?: (string) ($user['username'] ?? 'ผู้ดูแล');
            $actorUsername = (string) ($user['username'] ?? '');
        }

        $this->logs->append([
            'document_id' => $batch['document_id'],
            'title' => $batch['title'],
            'channel' => (string) ($batch['channel'] ?? OversightService::CHANNEL_DEADLINE),
            'emails' => $batch['emails'],
            'trigger' => $trigger,
            'result' => $result,
            'message' => $message,
            'actor_name' => $actorName,
            'actor_username' => $actorUsername,
        ]);
    }
}
