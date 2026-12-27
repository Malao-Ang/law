<?php

namespace App\Services;

use App\Services\Auth\CurrentUser;
use App\Services\Auth\DocumentAccess;
use App\Services\Auth\MongoUserStore;
use App\Services\MasterData\UnitStore;
use App\Services\Permissions\PermissionStore;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class LawCommentService
{
    /** @var array<string, string> */
    public const TYPES = [
        'question' => 'ข้อซักถาม',
        'suggestion' => 'ข้อเสนอแนะ',
        'incorrect' => 'แจ้งข้อมูลไม่ถูกต้อง',
        'other' => 'อื่น ๆ',
    ];

    /** @var array<string, string> */
    public const STATUSES = [
        'pending' => 'รอพิจารณา',
        'answered' => 'ตอบแล้ว',
        'archived' => 'จัดเก็บเข้าคลัง',
    ];

    public const MAX_FILES = 5;

    public function __construct(
        private readonly LawCommentStore $comments,
        private readonly ReviewStore $documents,
        private readonly DocumentAccess $access,
        private readonly CurrentUser $currentUser,
        private readonly UnitStore $units,
        private readonly PermissionStore $permissions,
    ) {}

    /**
     * @param  array{type?: string, status?: string, visibility?: string, q?: string, sort?: string, limit?: int}  $filters
     * @return array<string, mixed>
     */
    public function list(Request $request, string $documentId, array $filters): array
    {
        $review = $this->review($documentId);
        $this->access->authorizeRead($request, $this->accessDocument($documentId, $review));

        $viewer = $this->viewer($request);
        $staff = $this->isStaff($request);
        $visible = array_values(array_filter(
            $this->comments->forDocument($documentId),
            function (array $comment) use ($viewer, $staff): bool {
                if (! $staff && ($comment['status'] ?? '') === 'archived') {
                    return false;
                }

                return $this->canSee($comment, $viewer, $staff);
            },
        ));

        $items = $visible;
        $type = $filters['type'] ?? '';
        if (isset(self::TYPES[$type])) {
            $items = array_values(array_filter($items, fn (array $comment): bool => ($comment['type'] ?? '') === $type));
        }
        $status = $filters['status'] ?? '';
        if (isset(self::STATUSES[$status])) {
            $items = array_values(array_filter($items, fn (array $comment): bool => ($comment['status'] ?? '') === $status));
        }
        $visibility = $filters['visibility'] ?? 'all';
        if ($visibility === 'public') {
            $items = array_values(array_filter($items, fn (array $comment): bool => ($comment['visibility'] ?? '') === 'public'));
        } elseif ($visibility === 'mine') {
            $items = array_values(array_filter(
                $items,
                fn (array $comment): bool => $viewer !== null && ($comment['author_username'] ?? '') === $viewer['username'] && ($comment['visibility'] ?? '') === 'private',
            ));
        }

        $query = trim((string) ($filters['q'] ?? ''));
        if ($query !== '') {
            $needle = mb_strtolower($query);
            $items = array_values(array_filter($items, function (array $comment) use ($needle): bool {
                $reply = is_array($comment['reply'] ?? null) ? (string) ($comment['reply']['body'] ?? '') : '';
                $haystack = mb_strtolower(implode(' ', [
                    (string) ($comment['body'] ?? ''),
                    (string) ($comment['section_ref'] ?? ''),
                    (string) ($comment['author_name'] ?? ''),
                    (string) ($comment['code'] ?? ''),
                    $reply,
                ]));

                return str_contains($haystack, $needle);
            }));
        }

        $sort = ($filters['sort'] ?? 'newest') === 'oldest' ? 'oldest' : 'newest';
        usort($items, function (array $left, array $right) use ($sort): int {
            $compare = strcmp((string) ($left['created_at'] ?? ''), (string) ($right['created_at'] ?? ''));

            return $sort === 'oldest' ? $compare : -$compare;
        });

        $total = count($items);
        $limit = max(1, min((int) ($filters['limit'] ?? 200), 200));
        $items = array_slice($items, 0, $limit);

        return [
            'document' => [
                'id' => $documentId,
                'title' => trim((string) (($review['law_meta']['title'] ?? '') ?: '')),
            ],
            'items' => array_map(fn (array $comment): array => $this->present($comment, $viewer), $items),
            'total' => $total,
            'counts' => $this->counts($visible, $viewer),
            'can_reply' => $this->isOriginCommentManager($request, $this->documentIndex([$documentId])[$documentId] ?? null),
        ];
    }

    /**
     * @param  array{status?: string, type?: string, unit?: string, date?: string, q?: string, page?: int, per_page?: int}  $filters
     * @return array<string, mixed>
     */
    public function adminList(Request $request, array $filters): array
    {
        $this->assertStaff($request);
        $viewer = $this->viewer($request);
        $raw = $this->comments->all();
        $documentIds = array_values(array_unique(array_filter(array_map(
            static fn (array $comment): string => (string) ($comment['document_id'] ?? ''),
            $raw,
        ))));
        $docs = $this->documentIndex($documentIds);
        $allowedUnits = $this->adminUnitScope($request);

        $items = array_values(array_filter(
            $raw,
            function (array $comment) use ($request, $docs): bool {
                $documentId = (string) ($comment['document_id'] ?? '');

                return $this->canAccessAdminComment($request, $comment, $docs[$documentId] ?? null);
            },
        ));

        $counts = [
            'all' => count($items),
            'pending' => 0,
            'answered' => 0,
            'archived' => 0,
        ];
        foreach ($items as $comment) {
            $status = (string) ($comment['status'] ?? 'pending');
            if (isset($counts[$status])) {
                $counts[$status]++;
            }
        }

        $status = $filters['status'] ?? '';
        if ($status !== '' && $status !== 'all' && isset(self::STATUSES[$status])) {
            $items = array_values(array_filter($items, fn (array $comment): bool => ($comment['status'] ?? '') === $status));
        }

        $type = $filters['type'] ?? '';
        if (isset(self::TYPES[$type])) {
            $items = array_values(array_filter($items, fn (array $comment): bool => ($comment['type'] ?? '') === $type));
        }

        $date = trim((string) ($filters['date'] ?? ''));
        if ($date !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1) {
            $items = array_values(array_filter($items, function (array $comment) use ($date): bool {
                $created = (string) ($comment['created_at'] ?? '');

                return str_starts_with($created, $date);
            }));
        }

        $query = trim((string) ($filters['q'] ?? ''));
        if ($query !== '') {
            $needle = mb_strtolower($query);
            $items = array_values(array_filter($items, function (array $comment) use ($needle, $docs): bool {
                $doc = $docs[(string) ($comment['document_id'] ?? '')] ?? null;
                $haystack = mb_strtolower(implode(' ', [
                    (string) ($comment['code'] ?? ''),
                    (string) ($comment['_id'] ?? ''),
                    (string) ($comment['body'] ?? ''),
                    (string) ($comment['author_name'] ?? ''),
                    (string) ($comment['section_ref'] ?? ''),
                    (string) ($doc['title'] ?? ''),
                ]));

                return str_contains($haystack, $needle);
            }));
        }

        $unitGroups = $this->commentUnitGroups($items, $docs);
        $units = $this->commentFilterUnits($items, $docs, $allowedUnits);

        $unit = trim((string) ($filters['unit'] ?? ''));
        if ($unit !== '') {
            $items = array_values(array_filter($items, function (array $comment) use ($docs, $unit): bool {
                return $this->commentMatchesUnit($comment, $docs[(string) ($comment['document_id'] ?? '')] ?? null, $unit);
            }));
        }

        usort($items, fn (array $a, array $b): int => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));

        $total = count($items);
        $perPage = max(1, min((int) ($filters['per_page'] ?? 20), 100));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $lastPage = max(1, (int) ceil($total / $perPage));
        if ($page > $lastPage) {
            $page = $lastPage;
        }
        $slice = array_slice($items, ($page - 1) * $perPage, $perPage);

        return [
            'items' => array_map(fn (array $comment): array => $this->presentAdmin($comment, $viewer, $docs, false, $request), $slice),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'last_page' => $lastPage,
            'counts' => $counts,
            'types' => self::TYPES,
            'statuses' => self::STATUSES,
            'units' => array_values($units),
            'unit_groups' => $unitGroups,
        ];
    }

    /** @return array<string, mixed> */
    public function adminShow(Request $request, string $commentId): array
    {
        $this->assertStaff($request);
        $comment = $this->findForAdmin($request, $commentId);
        $viewer = $this->viewer($request);
        $docs = $this->documentIndex([(string) ($comment['document_id'] ?? '')]);

        return $this->presentAdmin($comment, $viewer, $docs, true, $request);
    }

    /**
     * @return list<array{code: string, name: string}>
     */
    public function reviewerUnits(): array
    {
        $units = [];
        foreach ($this->units->all() as $unit) {
            if (($unit['is_active'] ?? true) === false) {
                continue;
            }
            $code = trim((string) ($unit['code'] ?? ''));
            $name = trim((string) ($unit['name'] ?? ''));
            if ($code === '' || $name === '') {
                continue;
            }
            $units[] = ['code' => $code, 'name' => $name];
        }
        usort($units, fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $units;
    }

    /**
     * @param  list<UploadedFile>  $files
     * @return array<string, mixed>
     */
    public function create(Request $request, string $documentId, array $input, array $files): array
    {
        $review = $this->review($documentId);
        $this->access->authorizeRead($request, $this->accessDocument($documentId, $review));

        $author = $this->viewer($request);
        abort_if($author === null, 401, 'กรุณาเข้าสู่ระบบก่อนแสดงความคิดเห็น');
        abort_if(count($files) > self::MAX_FILES, 422, 'แนบไฟล์ได้ไม่เกิน 5 ไฟล์');

        $id = 'cmt_'.bin2hex(random_bytes(8));
        $attachments = $this->storeFiles($id, $files);
        $now = now()->toIso8601String();
        $section = trim((string) ($input['section_ref'] ?? ''));
        $comment = [
            '_id' => $id,
            'code' => $this->comments->nextCode(),
            'document_id' => $documentId,
            'type' => (string) $input['type'],
            'body' => trim((string) $input['body']),
            'section_ref' => $section === '' ? null : $section,
            // ผู้ใช้ส่งแล้วเป็น Private จนกว่าเจ้าหน้าที่จะเลือกการมองเห็นตอนเผยแพร่คำตอบ
            'visibility' => 'private',
            'reveal_name' => true,
            'notify' => true,
            'status' => 'pending',
            'author_username' => (string) $author['username'],
            'author_name' => $this->displayName($author),
            'attachments' => $attachments,
            'reply' => null,
            'reply_draft' => null,
            'replies' => [],
            'created_at' => $now,
            'updated_at' => $now,
        ];

        try {
            $this->comments->insert($comment);
        } catch (\Throwable $exception) {
            $this->deleteFiles($attachments);
            throw $exception;
        }

        return $this->present($comment, $author);
    }

    /** @return array<string, mixed> */
    public function reply(Request $request, string $documentId, string $commentId, string $body): array
    {
        $review = $this->review($documentId);
        $this->access->authorizeRead($request, $this->accessDocument($documentId, $review));
        abort_unless($this->isStaff($request), 403, 'เฉพาะเจ้าหน้าที่ที่ตอบกลับความคิดเห็นได้');
        $docs = $this->documentIndex([$documentId]);
        abort_unless(
            $this->isOriginCommentManager($request, $docs[$documentId] ?? null),
            403,
            'เฉพาะหน่วยงานที่ดูแลกฎหมายนี้ตอบกลับความคิดเห็นได้',
        );

        $comment = $this->comments->find($commentId);
        abort_if($comment === null || ($comment['document_id'] ?? '') !== $documentId, 404, 'ไม่พบความคิดเห็น');
        abort_unless($this->canSee($comment, $this->viewer($request), true), 404, 'ไม่พบความคิดเห็น');

        return $this->saveReply($request, $comment, [
            'body' => $body,
            'visibility' => (string) ($comment['visibility'] ?? 'public'),
            'forward_for_review' => false,
            'as_draft' => false,
        ], []);
    }

    /**
     * @param  list<UploadedFile>  $files
     * @param  array{body: string, visibility?: string, forward_for_review?: bool, forward_unit_codes?: list<string>, as_draft?: bool}  $input
     * @return array<string, mixed>
     */
    public function adminReply(Request $request, string $commentId, array $input, array $files): array
    {
        $this->assertStaff($request);
        $comment = $this->findForAdmin($request, $commentId);

        return $this->saveReply($request, $comment, $input, $files);
    }

    /**
     * @param  array{visibility: string, reason: string}  $input
     * @return array<string, mixed>
     */
    public function updateVisibility(Request $request, string $commentId, array $input): array
    {
        $this->assertStaff($request);
        $comment = $this->findForAdmin($request, $commentId);
        $this->assertOriginCommentManager($request, $comment);
        $visibility = $input['visibility'] === 'private' ? 'private' : 'public';
        $reason = trim((string) $input['reason']);
        abort_if($reason === '', 422, 'กรุณาระบุเหตุผล');

        $now = now()->toIso8601String();
        $history = is_array($comment['visibility_history'] ?? null) ? $comment['visibility_history'] : [];
        $staff = $this->viewer($request);
        $history[] = [
            'from' => ($comment['visibility'] ?? 'public') === 'private' ? 'private' : 'public',
            'to' => $visibility,
            'reason' => $reason,
            'author_name' => $staff ? $this->displayName($staff) : 'เจ้าหน้าที่',
            'author_username' => (string) ($staff['username'] ?? ''),
            'created_at' => $now,
        ];

        $this->comments->update($commentId, [
            'visibility' => $visibility,
            'visibility_history' => $history,
            'updated_at' => $now,
        ]);
        $comment['visibility'] = $visibility;
        $comment['visibility_history'] = $history;
        $comment['updated_at'] = $now;

        $docs = $this->documentIndex([(string) ($comment['document_id'] ?? '')]);

        return $this->presentAdmin($comment, $staff, $docs, true, $request);
    }

    /**
     * @param  array{reason: string}  $input
     * @return array<string, mixed>
     */
    public function archive(Request $request, string $commentId, array $input): array
    {
        $this->assertStaff($request);
        $comment = $this->findForAdmin($request, $commentId);
        $this->assertOriginCommentManager($request, $comment);
        $reason = trim((string) $input['reason']);
        abort_if($reason === '', 422, 'กรุณาระบุเหตุผล');

        $now = now()->toIso8601String();
        $staff = $this->viewer($request);
        $this->comments->update($commentId, [
            'status' => 'archived',
            'archive_reason' => $reason,
            'archived_at' => $now,
            'archived_by' => $staff ? $this->displayName($staff) : 'เจ้าหน้าที่',
            'updated_at' => $now,
        ]);
        $comment['status'] = 'archived';
        $comment['archive_reason'] = $reason;
        $comment['archived_at'] = $now;
        $comment['updated_at'] = $now;

        $docs = $this->documentIndex([(string) ($comment['document_id'] ?? '')]);

        return $this->presentAdmin($comment, $staff, $docs, true, $request);
    }

    /** @return array{comment: array<string, mixed>, file: array<string, mixed>} */
    public function attachment(Request $request, string $documentId, string $commentId, string $fileId): array
    {
        $review = $this->review($documentId);
        $this->access->authorizeRead($request, $this->accessDocument($documentId, $review));

        $comment = $this->comments->find($commentId);
        abort_if($comment === null || ($comment['document_id'] ?? '') !== $documentId, 404, 'ไม่พบไฟล์แนบ');
        abort_unless($this->canSee($comment, $this->viewer($request), $this->isStaff($request)), 404, 'ไม่พบไฟล์แนบ');

        foreach ($this->allAttachments($comment) as $file) {
            if (($file['id'] ?? '') === $fileId) {
                abort_unless(Storage::disk('local')->exists((string) ($file['path'] ?? '')), 404, 'ไม่พบไฟล์แนบ');

                return ['comment' => $comment, 'file' => $file];
            }
        }

        abort(404, 'ไม่พบไฟล์แนบ');
    }

    /** @return array{comment: array<string, mixed>, file: array<string, mixed>} */
    public function adminAttachment(Request $request, string $commentId, string $fileId): array
    {
        $this->assertStaff($request);
        $comment = $this->findForAdmin($request, $commentId);

        foreach ($this->allAttachments($comment) as $file) {
            if (($file['id'] ?? '') === $fileId) {
                abort_unless(Storage::disk('local')->exists((string) ($file['path'] ?? '')), 404, 'ไม่พบไฟล์แนบ');

                return ['comment' => $comment, 'file' => $file];
            }
        }

        abort(404, 'ไม่พบไฟล์แนบ');
    }

    /**
     * @param  array{body: string, visibility?: string, forward_for_review?: bool, forward_unit_codes?: list<string>, as_draft?: bool}  $input
     * @param  list<UploadedFile>  $files
     * @param  array<string, mixed>  $comment
     * @return array<string, mixed>
     */
    private function saveReply(Request $request, array $comment, array $input, array $files): array
    {
        $staff = $this->viewer($request);
        abort_if($staff === null, 401, 'กรุณาเข้าสู่ระบบ');
        abort_if(($comment['status'] ?? '') === 'archived', 422, 'รายการนี้ถูกจัดเก็บเข้าคลังแล้ว');
        abort_if(count($files) > self::MAX_FILES, 422, 'แนบไฟล์ได้ไม่เกิน 5 ไฟล์');

        $body = trim((string) ($input['body'] ?? ''));
        abort_if($body === '', 422, 'กรุณาระบุคำตอบจากเจ้าหน้าที่');

        $commentId = (string) ($comment['_id'] ?? '');
        $attachments = $this->storeFiles($commentId.'/replies', $files);
        $now = now()->toIso8601String();
        $asDraft = (bool) ($input['as_draft'] ?? false);
        $docsForAccess = $this->documentIndex([(string) ($comment['document_id'] ?? '')]);
        $doc = $docsForAccess[(string) ($comment['document_id'] ?? '')] ?? null;
        $origin = $this->isOriginCommentManager($request, $doc);
        $draftSlot = $this->replyDraftSlot($request, $doc);
        $forward = (bool) ($input['forward_for_review'] ?? false);
        $forwardCodes = $input['forward_unit_codes'] ?? [];
        // ฝั่งที่ถูกส่งต่อคุยภายในต่อได้ แต่ยังไม่เผยแพร่เอง ให้หน่วยงานต้นทางเป็นผู้ยืนยัน
        if (! $origin) {
            $forward = true;
            if (! is_array($forwardCodes) || $forwardCodes === []) {
                $forwardCodes = $this->existingForwardUnitCodes($comment);
            }
        }
        $visibility = (($input['visibility'] ?? $comment['visibility'] ?? 'public') === 'private') ? 'private' : 'public';
        $forwardUnits = $this->resolveForwardUnits($forward, $forwardCodes, ! $asDraft);

        if ($asDraft) {
            $draft = [
                'body' => $body,
                'attachments' => $attachments,
                'visibility' => $visibility,
                'forward_for_review' => $forward,
                'forward_units' => $forwardUnits,
                'author_name' => $this->displayName($staff),
                'author_username' => (string) $staff['username'],
                'updated_at' => $now,
            ];
            $drafts = is_array($comment['reply_drafts'] ?? null) ? $comment['reply_drafts'] : [];
            $drafts[$draftSlot] = $draft;
            $fields = [
                'reply_drafts.'.$draftSlot => $draft,
                'updated_at' => $now,
            ];
            if ($this->legacyDraftBelongsToViewer($comment, $staff)) {
                $fields['reply_draft'] = null;
                $comment['reply_draft'] = null;
            }
            $this->comments->update($commentId, $fields);
            $comment['reply_drafts'] = $drafts;
            $comment['updated_at'] = $now;
            $docs = $this->documentIndex([(string) ($comment['document_id'] ?? '')]);

            return $this->presentAdmin($comment, $staff, $docs, true, $request);
        }

        $replies = is_array($comment['replies'] ?? null) ? $comment['replies'] : [];
        if ($replies === [] && is_array($comment['reply'] ?? null)) {
            $legacy = $comment['reply'];
            $replies[] = [
                'id' => 'rep_legacy',
                'body' => (string) ($legacy['body'] ?? ''),
                'author_name' => (string) ($legacy['author_name'] ?? 'เจ้าหน้าที่'),
                'author_username' => (string) ($legacy['author_username'] ?? ''),
                'created_at' => (string) ($legacy['created_at'] ?? $now),
                'attachments' => [],
                'visibility' => (string) ($comment['visibility'] ?? 'public'),
                'status' => 'published',
            ];
        }

        $entry = [
            'id' => 'rep_'.bin2hex(random_bytes(6)),
            'body' => $body,
            'author_name' => $this->displayName($staff),
            'author_username' => (string) $staff['username'],
            'created_at' => $now,
            'attachments' => array_map(fn (array $file): array => [
                'id' => (string) ($file['id'] ?? ''),
                'name' => (string) ($file['name'] ?? 'ไฟล์แนบ'),
                'size' => (int) ($file['size'] ?? 0),
                'mime' => (string) ($file['mime'] ?? 'application/octet-stream'),
                'path' => (string) ($file['path'] ?? ''),
            ], $attachments),
            'visibility' => $visibility,
            'status' => $forward ? 'pending_review' : 'published',
            'forward_units' => $forwardUnits,
        ];
        $replies[] = $entry;

        $drafts = is_array($comment['reply_drafts'] ?? null) ? $comment['reply_drafts'] : [];
        unset($drafts[$draftSlot]);
        $fields = [
            'replies' => $replies,
            'reply_drafts.'.$draftSlot => null,
            'updated_at' => $now,
        ];
        if ($this->legacyDraftBelongsToViewer($comment, $staff) || ! is_array($comment['reply_draft'] ?? null)) {
            $fields['reply_draft'] = null;
        }

        if (! $forward) {
            $fields['reply'] = [
                'body' => $body,
                'author_name' => $this->displayName($staff),
                'author_username' => (string) $staff['username'],
                'created_at' => $now,
                'attachments' => array_map(fn (array $file): array => [
                    'id' => (string) ($file['id'] ?? ''),
                    'name' => (string) ($file['name'] ?? 'ไฟล์แนบ'),
                    'size' => (int) ($file['size'] ?? 0),
                    'mime' => (string) ($file['mime'] ?? 'application/octet-stream'),
                ], $attachments),
            ];
            $fields['status'] = 'answered';
            $fields['visibility'] = $visibility;
        }

        try {
            $this->comments->update($commentId, $fields);
        } catch (\Throwable $exception) {
            $this->deleteFiles($attachments);
            throw $exception;
        }

        foreach ($fields as $key => $value) {
            if (str_contains($key, '.')) {
                continue;
            }
            $comment[$key] = $value;
        }
        $comment['reply_drafts'] = $drafts;

        $docs = $this->documentIndex([(string) ($comment['document_id'] ?? '')]);

        return $this->presentAdmin($comment, $staff, $docs, true, $request);
    }

    /** @return array<string, mixed> */
    private function findForAdmin(Request $request, string $commentId): array
    {
        $comment = $this->comments->find($commentId);
        abort_if($comment === null, 404, 'ไม่พบความคิดเห็น');

        $docs = $this->documentIndex([(string) ($comment['document_id'] ?? '')]);
        abort_unless(
            $this->canAccessAdminComment($request, $comment, $docs[(string) ($comment['document_id'] ?? '')] ?? null),
            404,
            'ไม่พบความคิดเห็น',
        );

        return $comment;
    }

    private function assertStaff(Request $request): void
    {
        abort_if($this->viewer($request) === null, 401, 'กรุณาเข้าสู่ระบบ');
        abort_unless($this->isStaff($request), 403, 'เฉพาะเจ้าหน้าที่ที่เข้าถึงได้');
    }

    /** @return list<string>|null null = unrestricted (super admin) */
    private function adminUnitScope(Request $request): ?array
    {
        $user = $this->viewer($request);
        if ($user === null) {
            return [];
        }
        if (($user['is_super_admin'] ?? false) === true) {
            return null;
        }
        $active = $this->activeUnitCode($request);

        return $active !== '' ? [$active] : [];
    }

    /**
     * @param  array<string, mixed>  $comment
     * @param  array<string, mixed>|null  $doc
     */
    private function commentMatchesUnit(array $comment, ?array $doc, string $unit): bool
    {
        if ($doc !== null && (string) ($doc['owner_unit_code'] ?? '') === $unit) {
            return true;
        }

        return in_array($unit, $this->existingForwardUnitCodes($comment), true);
    }

    /**
     * ช่องหน่วยงานของรายการ: หน่วยเจ้าของเอกสาร และหน่วยที่ถูกส่งต่อตรวจสอบ
     *
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, array<string, mixed>>  $docs
     * @param  list<string>|null  $allowedUnits
     * @return list<array{code: string, name: string}>
     */
    private function commentFilterUnits(array $items, array $docs, ?array $allowedUnits): array
    {
        $units = [];
        foreach ($items as $comment) {
            $doc = $docs[(string) ($comment['document_id'] ?? '')] ?? null;
            $owner = trim((string) ($doc['owner_unit_code'] ?? ''));
            if ($owner !== '') {
                $this->rememberFilterUnit($units, $owner, (string) ($doc['unit_name'] ?? $owner), $allowedUnits);
            }
            foreach ($this->existingForwardUnitCodes($comment) as $code) {
                $found = $this->units->find($code);
                $name = is_array($found) ? trim((string) ($found['name'] ?? '')) : '';
                $this->rememberFilterUnit($units, $code, $name !== '' ? $name : $code, $allowedUnits);
            }
        }
        $rows = array_values($units);
        usort($rows, fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $rows;
    }

    /**
     * @param  array<string, array{code: string, name: string}>  $units
     * @param  list<string>|null  $allowedUnits
     */
    private function rememberFilterUnit(array &$units, string $code, string $name, ?array $allowedUnits): void
    {
        if ($code === '' || isset($units[$code])) {
            return;
        }
        if ($allowedUnits !== null && ! in_array($code, $allowedUnits, true)) {
            return;
        }
        $units[$code] = [
            'code' => $code,
            'name' => $name !== '' ? $name : $code,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, array<string, mixed>>  $docs
     * @return list<array{code: string, name: string, total: int, pending: int}>
     */
    private function commentUnitGroups(array $items, array $docs): array
    {
        $groups = [];
        foreach ($items as $comment) {
            $doc = $docs[(string) ($comment['document_id'] ?? '')] ?? null;
            $code = trim((string) ($doc['owner_unit_code'] ?? ''));
            $name = trim((string) ($doc['unit_name'] ?? ''));
            if ($code === '') {
                $code = '_none';
                $name = $name !== '' ? $name : 'ไม่ระบุหน่วยงาน';
            }
            if (! isset($groups[$code])) {
                $groups[$code] = [
                    'code' => $code,
                    'name' => $name !== '' ? $name : $code,
                    'total' => 0,
                    'pending' => 0,
                ];
            }
            $groups[$code]['total']++;
            if ((string) ($comment['status'] ?? '') === 'pending') {
                $groups[$code]['pending']++;
            }
        }
        $rows = array_values($groups);
        usort($rows, fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $rows;
    }

    private function activeUnitCode(Request $request): string
    {
        $active = $request->hasSession() ? $request->session()->get(CurrentUser::ACTIVE_UNIT_KEY) : null;

        return is_string($active) ? $active : '';
    }

    /**
     * จัดการความคิดเห็นตามหน่วยงานที่ login อยู่
     * comment admin ของหน่วยงาน: ยังไม่มีบทบาทนี้ในระบบ ใช้เจ้าหน้าที่ของหน่วยงานที่เลือกอยู่ไปก่อน
     * ต้องคุยรับ requirement ก่อน จึงยังไม่แยกสิทธิ์ admin ความคิดเห็นรายหน่วยงาน
     *
     * @param  array<string, mixed>  $comment
     * @param  array<string, mixed>|null  $doc
     */
    private function canAccessAdminComment(Request $request, array $comment, ?array $doc): bool
    {
        $viewer = $this->viewer($request);
        if ($viewer === null) {
            return false;
        }
        if (($viewer['is_super_admin'] ?? false) === true) {
            return true;
        }
        if (! $this->isStaff($request)) {
            return false;
        }

        return $this->isOriginCommentManager($request, $doc, $viewer)
            || $this->isForwardedCommentManager($request, $comment);
    }

    /**
     * ฝั่งต้นทาง: หน่วยงานเจ้าของกฎหมาย และกลุ่มที่ถูกกำหนดให้เห็นกฎหมายฉบับนั้น
     *
     * @param  array<string, mixed>|null  $doc
     * @param  array<string, mixed>|null  $viewer
     */
    private function isOriginCommentManager(Request $request, ?array $doc, ?array $viewer = null): bool
    {
        $viewer ??= $this->viewer($request);
        if ($viewer === null || $doc === null) {
            return false;
        }
        if (($viewer['is_super_admin'] ?? false) === true) {
            return true;
        }
        if (! $this->isStaff($request)) {
            return false;
        }

        $unit = $this->activeUnitCode($request);
        $audience = $this->lawCommentAudience($doc);
        if ($unit !== '' && in_array($unit, $audience['units'], true)) {
            return true;
        }

        return in_array((string) ($viewer['username'] ?? ''), $audience['users'], true);
    }

    /** @param  array<string, mixed>  $comment */
    private function isForwardedCommentManager(Request $request, array $comment): bool
    {
        $unit = $this->activeUnitCode($request);
        if ($unit === '') {
            return false;
        }

        return in_array($unit, $this->existingForwardUnitCodes($comment), true);
    }

    /** @param  array<string, mixed>  $comment */
    private function assertOriginCommentManager(Request $request, array $comment): void
    {
        $docs = $this->documentIndex([(string) ($comment['document_id'] ?? '')]);
        abort_unless(
            $this->isOriginCommentManager($request, $docs[(string) ($comment['document_id'] ?? '')] ?? null),
            403,
            'เฉพาะหน่วยงานที่ดูแลกฎหมายนี้ดำเนินการนี้ได้',
        );
    }

    /**
     * @param  array<string, mixed>  $doc
     * @return array{units: list<string>, users: list<string>}
     */
    private function lawCommentAudience(array $doc): array
    {
        $units = [];
        $users = [];
        $owner = trim((string) ($doc['owner_unit_code'] ?? ''));
        if ($owner !== '') {
            $units[$owner] = $owner;
        }

        $groupIds = is_array($doc['permission_group_ids'] ?? null) ? $doc['permission_group_ids'] : [];
        if ($groupIds !== []) {
            foreach ($groupIds as $groupId) {
                $group = $this->permissions->findGroup((string) $groupId);
                if (! is_array($group)) {
                    continue;
                }
                foreach ((array) ($group['unit_ids'] ?? []) as $code) {
                    $code = trim((string) $code);
                    if ($code !== '') {
                        $units[$code] = $code;
                    }
                }
                foreach ((array) ($group['user_ids'] ?? []) as $username) {
                    $username = trim((string) $username);
                    if ($username !== '') {
                        $users[$username] = $username;
                    }
                }
            }
        } else {
            foreach ((array) ($doc['allowed_unit_codes'] ?? []) as $code) {
                $code = trim((string) $code);
                if ($code !== '') {
                    $units[$code] = $code;
                }
            }
            foreach ((array) ($doc['allowed_usernames'] ?? []) as $username) {
                $username = trim((string) $username);
                if ($username !== '') {
                    $users[$username] = $username;
                }
            }
        }

        return [
            'units' => array_values($units),
            'users' => array_values($users),
        ];
    }

    /**
     * @param  array<string, mixed>  $comment
     * @return list<string>
     */
    private function existingForwardUnitCodes(array $comment): array
    {
        $codes = [];
        foreach (is_array($comment['replies'] ?? null) ? $comment['replies'] : [] as $reply) {
            if (! is_array($reply)) {
                continue;
            }
            foreach (is_array($reply['forward_units'] ?? null) ? $reply['forward_units'] : [] as $unit) {
                $code = trim((string) (is_array($unit) ? ($unit['code'] ?? '') : $unit));
                if ($code !== '') {
                    $codes[$code] = $code;
                }
            }
        }

        return array_values($codes);
    }

    /**
     * @param  list<string>|null  $onlyIds
     * @return array<string, array<string, mixed>>
     */
    private function documentIndex(?array $onlyIds = null): array
    {
        $index = [];
        $wanted = $onlyIds === null ? null : array_fill_keys($onlyIds, true);

        foreach ($this->documents->listLawMeta() as $row) {
            $id = (string) ($row['document_id'] ?? '');
            if ($id === '' || ($wanted !== null && ! isset($wanted[$id]))) {
                continue;
            }
            $unitCode = isset($row['owner_unit_code']) ? (string) $row['owner_unit_code'] : '';
            $unitName = '';
            if ($unitCode !== '') {
                $unit = $this->units->find($unitCode);
                $unitName = is_array($unit) ? trim((string) ($unit['name'] ?? '')) : '';
            }
            $agencies = is_array($row['agencies'] ?? null) ? $row['agencies'] : [];
            $agency = trim((string) ($agencies[0] ?? $row['agency'] ?? ''));
            $index[$id] = [
                'title' => trim((string) ($row['title'] ?? $id)),
                'owner_unit_code' => $unitCode !== '' ? $unitCode : null,
                'unit_name' => $unitName !== '' ? $unitName : ($agency !== '' ? $agency : ' '),
                'agency' => $agency !== '' ? $agency : ($unitName !== '' ? $unitName : ' '),
                'access_scope' => ($row['access_scope'] ?? 'public') === 'private' ? 'private' : 'public',
                'permission_group_ids' => is_array($row['permission_group_ids'] ?? null) ? array_values(array_filter(array_map('strval', $row['permission_group_ids']))) : [],
                'allowed_unit_codes' => is_array($row['allowed_unit_codes'] ?? null) ? array_values(array_filter(array_map('strval', $row['allowed_unit_codes']))) : [],
                'allowed_usernames' => is_array($row['allowed_usernames'] ?? null) ? array_values(array_filter(array_map('strval', $row['allowed_usernames']))) : [],
            ];
        }

        if ($wanted !== null) {
            foreach (array_keys($wanted) as $id) {
                if (isset($index[$id]) || $id === '') {
                    continue;
                }
                try {
                    $review = $this->documents->getReviewDocument($id);
                } catch (RuntimeException) {
                    continue;
                }
                $meta = is_array($review['law_meta'] ?? null) ? $review['law_meta'] : [];
                $status = $this->documents->getStatus($id) ?? [];
                $unitCode = (string) ($status['owner_unit_code'] ?? '');
                $unitName = '';
                if ($unitCode !== '') {
                    $unit = $this->units->find($unitCode);
                    $unitName = is_array($unit) ? trim((string) ($unit['name'] ?? '')) : '';
                }
                $agency = trim((string) ($meta['agency'] ?? ''));
                $index[$id] = [
                    'title' => trim((string) ($meta['title'] ?? $id)),
                    'owner_unit_code' => $unitCode !== '' ? $unitCode : null,
                    'unit_name' => $unitName !== '' ? $unitName : ($agency !== '' ? $agency : ' '),
                    'agency' => $agency !== '' ? $agency : ($unitName !== '' ? $unitName : ' '),
                    'access_scope' => ($meta['access_scope'] ?? 'public') === 'private' ? 'private' : 'public',
                    'permission_group_ids' => is_array($meta['permission_group_ids'] ?? null) ? array_values(array_filter(array_map('strval', $meta['permission_group_ids']))) : [],
                    'allowed_unit_codes' => is_array($meta['allowed_unit_codes'] ?? null) ? array_values(array_filter(array_map('strval', $meta['allowed_unit_codes']))) : [],
                    'allowed_usernames' => is_array($meta['allowed_usernames'] ?? null) ? array_values(array_filter(array_map('strval', $meta['allowed_usernames']))) : [],
                ];
            }
        }

        return $index;
    }

    /** @return array<string, mixed> */
    private function review(string $documentId): array
    {
        try {
            return $this->documents->getReviewDocument($documentId);
        } catch (RuntimeException) {
            abort(404, 'ไม่พบเอกสาร');
        }
    }

    /**
     * @param  array<string, mixed>  $review
     * @return array<string, mixed>
     */
    private function accessDocument(string $documentId, array $review): array
    {
        $meta = is_array($review['law_meta'] ?? null) ? $review['law_meta'] : [];

        return $meta + ['document_id' => $documentId];
    }

    /** @return array<string, mixed>|null */
    private function viewer(Request $request): ?array
    {
        return $this->currentUser->user($request);
    }

    private function isStaff(Request $request): bool
    {
        $user = $this->viewer($request);
        if ($user === null) {
            return false;
        }

        return $this->currentUser->role($user, $request) !== MongoUserStore::ROLE_USER;
    }

    /**
     * @param  array<string, mixed>  $comment
     * @param  array<string, mixed>|null  $viewer
     */
    private function canSee(array $comment, ?array $viewer, bool $staff): bool
    {
        if (($comment['visibility'] ?? 'public') !== 'private') {
            return true;
        }
        if ($staff) {
            return true;
        }

        return $viewer !== null && ($comment['author_username'] ?? '') === ($viewer['username'] ?? '');
    }

    /**
     * @param  list<array<string, mixed>>  $comments
     * @param  array<string, mixed>|null  $viewer
     * @return array<string, mixed>
     */
    private function counts(array $comments, ?array $viewer): array
    {
        $types = array_fill_keys(array_keys(self::TYPES), 0);
        $statuses = array_fill_keys(array_keys(self::STATUSES), 0);
        $public = 0;
        $mine = 0;
        foreach ($comments as $comment) {
            $type = (string) ($comment['type'] ?? '');
            if (isset($types[$type])) {
                $types[$type]++;
            }
            $status = (string) ($comment['status'] ?? '');
            if (isset($statuses[$status])) {
                $statuses[$status]++;
            }
            if (($comment['visibility'] ?? '') === 'public') {
                $public++;
            }
            if ($viewer !== null && ($comment['author_username'] ?? '') === $viewer['username'] && ($comment['visibility'] ?? '') === 'private') {
                $mine++;
            }
        }

        return [
            'all' => count($comments),
            'types' => $types,
            'statuses' => $statuses,
            'visibility' => ['public' => $public, 'mine' => $mine],
        ];
    }

    /**
     * @param  array<string, mixed>  $comment
     * @param  array<string, mixed>|null  $viewer
     * @return array<string, mixed>
     */
    private function present(array $comment, ?array $viewer): array
    {
        $type = (string) ($comment['type'] ?? 'other');
        $status = (string) ($comment['status'] ?? 'pending');
        $reply = is_array($comment['reply'] ?? null) ? $comment['reply'] : null;
        $reveal = ($comment['reveal_name'] ?? true) !== false;
        $authorName = $reveal
            ? (string) ($comment['author_name'] ?? 'ผู้ใช้')
            : 'ไม่ระบุชื่อ';

        return [
            'id' => (string) ($comment['_id'] ?? ''),
            'code' => (string) ($comment['code'] ?? $comment['_id'] ?? ''),
            'document_id' => (string) ($comment['document_id'] ?? ''),
            'type' => $type,
            'type_label' => self::TYPES[$type] ?? $type,
            'body' => (string) ($comment['body'] ?? ''),
            'section_ref' => $comment['section_ref'] ?? null,
            'visibility' => ($comment['visibility'] ?? 'public') === 'private' ? 'private' : 'public',
            'reveal_name' => $reveal,
            'status' => $status,
            'status_label' => self::STATUSES[$status] ?? $status,
            'author_name' => $authorName,
            'is_mine' => $viewer !== null && ($comment['author_username'] ?? '') === ($viewer['username'] ?? ''),
            'created_at' => (string) ($comment['created_at'] ?? ''),
            'attachments' => $this->presentAttachments((array) ($comment['attachments'] ?? [])),
            'reply' => $reply === null ? null : [
                'body' => (string) ($reply['body'] ?? ''),
                'author_name' => (string) ($reply['author_name'] ?? 'เจ้าหน้าที่'),
                'created_at' => (string) ($reply['created_at'] ?? ''),
                'attachments' => $this->presentAttachments((array) ($reply['attachments'] ?? [])),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $comment
     * @param  array<string, mixed>|null  $viewer
     * @param  array<string, array<string, mixed>>  $docs
     * @return array<string, mixed>
     */
    private function presentAdmin(array $comment, ?array $viewer, array $docs, bool $detail = false, ?Request $request = null): array
    {
        $base = $this->present($comment, $viewer);
        // Admin always sees the real author name.
        $base['author_name'] = (string) ($comment['author_name'] ?? 'ผู้ใช้');
        $doc = $docs[(string) ($comment['document_id'] ?? '')] ?? null;
        $base['document_title'] = (string) ($doc['title'] ?? ' ');
        $base['unit_code'] = $doc['owner_unit_code'] ?? null;
        $base['unit_name'] = (string) ($doc['unit_name'] ?? ' ');
        $base['agency'] = (string) ($doc['agency'] ?? ' ');
        $base['notify'] = ($comment['notify'] ?? true) !== false;
        $base['reveal_name'] = ($comment['reveal_name'] ?? true) !== false;
        $base['attachment_count'] = count($base['attachments']);

        if (! $detail) {
            $base['body_preview'] = $this->preview((string) ($comment['body'] ?? ''), 120);

            return $base;
        }

        $replies = [];
        foreach (array_reverse(is_array($comment['replies'] ?? null) ? $comment['replies'] : []) as $index => $reply) {
            if (! is_array($reply)) {
                continue;
            }
            $replies[] = [
                'id' => (string) ($reply['id'] ?? ''),
                'version' => count(is_array($comment['replies'] ?? null) ? $comment['replies'] : []) - $index,
                'body' => (string) ($reply['body'] ?? ''),
                'author_name' => (string) ($reply['author_name'] ?? 'เจ้าหน้าที่'),
                'created_at' => (string) ($reply['created_at'] ?? ''),
                'status' => (string) ($reply['status'] ?? 'published'),
                'visibility' => (($reply['visibility'] ?? 'public') === 'private') ? 'private' : 'public',
                'attachments' => $this->presentAttachments((array) ($reply['attachments'] ?? [])),
                'forward_units' => $this->presentForwardUnits($reply['forward_units'] ?? []),
                'is_latest' => $index === 0,
            ];
        }

        $draft = $this->replyDraftForViewer($comment, $viewer, $request, $doc);
        $base['replies'] = $replies;
        $base['reply_draft'] = $draft === null ? null : [
            'body' => (string) ($draft['body'] ?? ''),
            'visibility' => (($draft['visibility'] ?? 'public') === 'private') ? 'private' : 'public',
            'forward_for_review' => (bool) ($draft['forward_for_review'] ?? false),
            'forward_units' => $this->presentForwardUnits($draft['forward_units'] ?? []),
            'updated_at' => (string) ($draft['updated_at'] ?? ''),
            'attachments' => $this->presentAttachments((array) ($draft['attachments'] ?? [])),
        ];
        $base['archive_reason'] = $comment['archive_reason'] ?? null;
        $base['archived_at'] = $comment['archived_at'] ?? null;
        $base['visibility_history'] = is_array($comment['visibility_history'] ?? null) ? $comment['visibility_history'] : [];
        if ($request !== null) {
            $origin = $this->isOriginCommentManager($request, $doc);
            $base['comment_side'] = $origin ? 'origin' : 'forwarded';
            $base['can_reply'] = true;
            $base['can_publish'] = $origin;
            $base['can_archive'] = $origin;
            $base['can_change_visibility'] = $origin;
        }

        return $base;
    }

    /**
     * @return list<array{code: string, name: string}>
     */
    private function resolveForwardUnits(bool $forward, mixed $codes, bool $require): array
    {
        if (! $forward) {
            return [];
        }

        $wanted = [];
        foreach (is_array($codes) ? $codes : [] as $code) {
            $code = trim((string) $code);
            if ($code !== '') {
                $wanted[$code] = $code;
            }
        }

        $available = [];
        foreach ($this->reviewerUnits() as $unit) {
            $available[$unit['code']] = $unit;
        }

        $resolved = [];
        foreach ($wanted as $code) {
            abort_unless(isset($available[$code]), 422, 'หน่วยงานที่เลือกไม่ถูกต้อง');
            $resolved[] = $available[$code];
        }

        if ($require) {
            abort_if($resolved === [], 422, 'กรุณาเลือกหน่วยงานผู้รับผิดชอบตรวจสอบ');
        }

        return $resolved;
    }

    /**
     * @return list<array{code: string, name: string}>
     */
    private function presentForwardUnits(mixed $units): array
    {
        $presented = [];
        foreach (is_array($units) ? $units : [] as $unit) {
            if (! is_array($unit)) {
                continue;
            }
            $code = trim((string) ($unit['code'] ?? ''));
            $name = trim((string) ($unit['name'] ?? ''));
            if ($code === '') {
                continue;
            }
            $presented[] = [
                'code' => $code,
                'name' => $name !== '' ? $name : $code,
            ];
        }

        return $presented;
    }

    /** @param list<mixed> $files @return list<array<string, mixed>> */
    private function presentAttachments(array $files): array
    {
        $attachments = [];
        foreach ($files as $file) {
            if (! is_array($file)) {
                continue;
            }
            $attachments[] = [
                'id' => (string) ($file['id'] ?? ''),
                'name' => (string) ($file['name'] ?? 'ไฟล์แนบ'),
                'size' => (int) ($file['size'] ?? 0),
                'mime' => (string) ($file['mime'] ?? 'application/octet-stream'),
            ];
        }

        return $attachments;
    }

    /**
     * @param  array<string, mixed>  $comment
     * @return list<array<string, mixed>>
     */
    private function allAttachments(array $comment): array
    {
        $files = [];
        foreach ((array) ($comment['attachments'] ?? []) as $file) {
            if (is_array($file)) {
                $files[] = $file;
            }
        }
        if (is_array($comment['reply'] ?? null)) {
            foreach ((array) ($comment['reply']['attachments'] ?? []) as $file) {
                if (is_array($file)) {
                    $files[] = $file;
                }
            }
        }
        foreach ((array) ($comment['replies'] ?? []) as $reply) {
            if (! is_array($reply)) {
                continue;
            }
            foreach ((array) ($reply['attachments'] ?? []) as $file) {
                if (is_array($file)) {
                    $files[] = $file;
                }
            }
        }
        foreach ($this->storedReplyDrafts($comment) as $draft) {
            foreach ((array) ($draft['attachments'] ?? []) as $file) {
                if (is_array($file)) {
                    $files[] = $file;
                }
            }
        }

        return $files;
    }

    /**
     * ร่างคำตอบแยกตามฝั่ง เพื่อไม่ให้ต้นทางกับหน่วยงานที่ถูกส่งต่อทับกัน
     *
     * @param  array<string, mixed>|null  $doc
     */
    private function replyDraftSlot(Request $request, ?array $doc): string
    {
        if ($this->isOriginCommentManager($request, $doc)) {
            return 'origin';
        }
        $unit = preg_replace('/[^A-Za-z0-9_]/', '', $this->activeUnitCode($request)) ?? '';

        return $unit !== '' ? 'unit_'.$unit : 'forwarded';
    }

    /**
     * @param  array<string, mixed>  $comment
     * @param  array<string, mixed>|null  $viewer
     * @param  array<string, mixed>|null  $doc
     * @return array<string, mixed>|null
     */
    private function replyDraftForViewer(array $comment, ?array $viewer, ?Request $request, ?array $doc): ?array
    {
        if ($request !== null) {
            $slot = $this->replyDraftSlot($request, $doc);
            $drafts = is_array($comment['reply_drafts'] ?? null) ? $comment['reply_drafts'] : [];
            if (is_array($drafts[$slot] ?? null)) {
                return $drafts[$slot];
            }
        }

        $legacy = is_array($comment['reply_draft'] ?? null) ? $comment['reply_draft'] : null;
        if ($legacy === null || ! $this->legacyDraftBelongsToViewer($comment, $viewer)) {
            return null;
        }

        return $legacy;
    }

    /**
     * @param  array<string, mixed>  $comment
     * @param  array<string, mixed>|null  $viewer
     */
    private function legacyDraftBelongsToViewer(array $comment, ?array $viewer): bool
    {
        $legacy = is_array($comment['reply_draft'] ?? null) ? $comment['reply_draft'] : null;
        if ($legacy === null || $viewer === null) {
            return false;
        }
        $author = trim((string) ($legacy['author_username'] ?? ''));

        return $author !== '' && $author === (string) ($viewer['username'] ?? '');
    }

    /**
     * @param  array<string, mixed>  $comment
     * @return list<array<string, mixed>>
     */
    private function storedReplyDrafts(array $comment): array
    {
        $drafts = [];
        if (is_array($comment['reply_draft'] ?? null)) {
            $drafts[] = $comment['reply_draft'];
        }
        foreach (is_array($comment['reply_drafts'] ?? null) ? $comment['reply_drafts'] : [] as $draft) {
            if (is_array($draft)) {
                $drafts[] = $draft;
            }
        }

        return $drafts;
    }

    private function preview(string $text, int $limit): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if (mb_strlen($text) <= $limit) {
            return $text;
        }

        return mb_substr($text, 0, $limit - 1).'…';
    }

    /** @param array<string, mixed> $author */
    private function displayName(array $author): string
    {
        $name = trim((string) ($author['name'] ?? ''));

        return $name !== '' ? $name : (string) ($author['username'] ?? 'ผู้ใช้');
    }

    /**
     * @param  list<UploadedFile>  $files
     * @return list<array<string, mixed>>
     */
    private function storeFiles(string $commentId, array $files): array
    {
        $stored = [];
        try {
            foreach ($files as $file) {
                $fileId = 'f_'.bin2hex(random_bytes(6));
                $path = $file->storeAs('law-comments/'.$commentId, $fileId, 'local');
                if (! is_string($path) || $path === '') {
                    throw new RuntimeException('บันทึกไฟล์แนบไม่สำเร็จ');
                }
                $stored[] = [
                    'id' => $fileId,
                    'name' => $this->safeName($file->getClientOriginalName()),
                    'mime' => (string) ($file->getClientMimeType() ?: 'application/octet-stream'),
                    'size' => (int) $file->getSize(),
                    'path' => $path,
                ];
            }
        } catch (\Throwable $exception) {
            $this->deleteFiles($stored);
            throw $exception;
        }

        return $stored;
    }

    /** @param list<array<string, mixed>> $attachments */
    private function deleteFiles(array $attachments): void
    {
        foreach ($attachments as $file) {
            $path = (string) ($file['path'] ?? '');
            if ($path !== '') {
                Storage::disk('local')->delete($path);
            }
        }
    }

    private function safeName(string $name): string
    {
        $base = trim(basename(str_replace('\\', '/', $name)));
        $base = preg_replace('/[^\p{L}\p{N}._\- ]/u', '', $base) ?? '';
        $base = trim($base);
        if ($base === '' || $base === '.' || $base === '..') {
            return 'attachment';
        }

        return mb_substr($base, 0, 180);
    }
}
