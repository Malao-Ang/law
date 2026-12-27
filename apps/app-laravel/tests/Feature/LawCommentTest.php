<?php

namespace Tests\Feature;

use App\Services\Auth\CurrentUser;
use App\Services\Auth\MongoUserStore;
use App\Services\MasterData\UnitStore;
use App\Services\Permissions\PermissionStore;
use App\Services\ReviewStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LawCommentTest extends TestCase
{
    private string $documentId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->documentId = 'doc_cmt_'.uniqid();
        $this->seedLaw($this->documentId, 'พระราชบัญญัติทดสอบ', '2024-01-01');
    }

    public function test_guest_can_list_public_comments_but_cannot_post(): void
    {
        $this->user('alice', 'Alice');
        $created = $this->as('alice')->post($this->uri(), [
            'type' => 'question',
            'body' => 'มาตรานี้ใช้กับใคร',
            'visibility' => 'public',
        ])->assertCreated()->json('comment');
        $this->assertSame('private', $created['visibility']);

        $this->flushSession();
        $this->withHeaders($this->headers())->getJson($this->uri())
            ->assertOk()
            ->assertJsonPath('total', 0)
            ->assertJsonPath('counts.all', 0)
            ->assertJsonPath('document.title', 'พระราชบัญญัติทดสอบ')
            ->assertJsonPath('can_reply', false);

        $this->user('staff', 'กองกฎหมาย', true);
        $this->as('staff', true)->post('/api/admin/comments/'.$created['id'].'/reply', [
            'body' => 'ใช้กับผู้มีหน้าที่ตามมาตรานี้',
            'visibility' => 'public',
            'forward_for_review' => '0',
            'as_draft' => '0',
        ])->assertOk()
            ->assertJsonPath('comment.visibility', 'public');

        $this->flushSession();
        $this->withHeaders($this->headers())->getJson($this->uri())
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('counts.all', 1)
            ->assertJsonPath('items.0.body', 'มาตรานี้ใช้กับใคร')
            ->assertJsonPath('items.0.is_mine', false)
            ->assertJsonPath('items.0.reply.body', 'ใช้กับผู้มีหน้าที่ตามมาตรานี้');

        $this->flushSession();
        $this->withHeaders($this->headers())->postJson($this->uri(), [
            'type' => 'question',
            'body' => 'ยังไม่ได้เข้าสู่ระบบ',
        ])->assertStatus(401);
    }

    public function test_private_comments_are_visible_only_to_the_author_and_staff(): void
    {
        $this->user('alice', 'Alice');
        $this->user('bob', 'Bob');
        $this->user('staff', 'เจ้าหน้าที่', true);

        $created = $this->as('alice')->post($this->uri(), [
            'type' => 'incorrect',
            'body' => 'ตัวเลขมาตราผิด',
            'section_ref' => 'มาตรา 3',
            'visibility' => 'private',
        ])->assertCreated()->json('comment');

        $this->assertSame('private', $created['visibility']);
        $this->assertTrue($created['is_mine']);

        $this->as('alice')->getJson($this->uri())
            ->assertOk()
            ->assertJsonPath('counts.visibility.mine', 1)
            ->assertJsonPath('items.0.body', 'ตัวเลขมาตราผิด');

        $this->as('bob')->getJson($this->uri())
            ->assertOk()
            ->assertJsonPath('total', 0)
            ->assertJsonPath('counts.all', 0);

        $this->as('staff', true)->getJson($this->uri())
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('can_reply', true)
            ->assertJsonPath('items.0.is_mine', false);
    }

    public function test_staff_reply_marks_the_comment_answered(): void
    {
        $this->user('alice', 'Alice');
        $this->user('staff', 'กองกฎหมาย', true);
        $id = $this->as('alice')->post($this->uri(), [
            'type' => 'suggestion',
            'body' => 'ขอให้เพิ่มคำอธิบาย',
            'visibility' => 'public',
        ])->assertCreated()->json('comment.id');

        $this->as('alice')->postJson($this->uri($id).'/reply', ['body' => 'รับทราบ'])
            ->assertStatus(403);

        $this->as('staff', true)->postJson($this->uri($id).'/reply', ['body' => 'จะนำไปประกอบการพิจารณา'])
            ->assertOk()
            ->assertJsonPath('comment.status', 'answered')
            ->assertJsonPath('comment.reply.body', 'จะนำไปประกอบการพิจารณา')
            ->assertJsonPath('comment.reply.author_name', 'กองกฎหมาย');

        $this->flushSession();
        $this->as('alice')->getJson($this->uri().'?status=answered')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('counts.statuses.pending', 0)
            ->assertJsonPath('counts.statuses.answered', 1);
    }

    public function test_filters_search_and_rejects_invalid_payloads(): void
    {
        $this->user('alice', 'Alice');
        $this->as('alice')->post($this->uri(), ['type' => 'question', 'body' => 'คำถามเรื่องขั้นตอน', 'visibility' => 'public'])->assertCreated();
        $this->as('alice')->post($this->uri(), ['type' => 'suggestion', 'body' => 'ข้อเสนอให้เขียนใหม่อ่านง่าย', 'visibility' => 'public'])->assertCreated();

        $this->as('alice')->getJson($this->uri().'?type=question')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('counts.types.question', 1)
            ->assertJsonPath('counts.types.suggestion', 1);

        $this->as('alice')->getJson($this->uri().'?q='.urlencode('อ่านง่าย'))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.type', 'suggestion');

        $this->as('alice')->postJson($this->uri(), ['type' => 'nope', 'body' => 'x'])->assertStatus(422);
        $this->as('alice')->post($this->uri(), [
            'type' => 'question',
            'body' => 'มีไฟล์เกิน',
            'attachments' => [
                UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'),
                UploadedFile::fake()->create('b.pdf', 10, 'application/pdf'),
                UploadedFile::fake()->create('c.pdf', 10, 'application/pdf'),
                UploadedFile::fake()->create('d.pdf', 10, 'application/pdf'),
                UploadedFile::fake()->create('e.pdf', 10, 'application/pdf'),
                UploadedFile::fake()->create('f.pdf', 10, 'application/pdf'),
            ],
        ])->assertStatus(422);

        $this->as('alice')->post($this->uri(), [
            'type' => 'question',
            'body' => 'ไฟล์ไม่รองรับ',
            'attachments' => [UploadedFile::fake()->create('note.exe', 10, 'application/octet-stream')],
        ])->assertStatus(422);
    }

    public function test_attachment_download_follows_comment_visibility(): void
    {
        $this->user('alice', 'Alice');
        $this->user('bob', 'Bob');
        $created = $this->as('alice')->post($this->uri(), [
            'type' => 'question',
            'body' => 'ขอส่งเอกสารประกอบ',
            'visibility' => 'private',
            'attachments' => [UploadedFile::fake()->create('หลักฐาน.pdf', 12, 'application/pdf')],
        ])->assertCreated()->json('comment');

        $fileId = $created['attachments'][0]['id'];
        $url = $this->uri($created['id']).'/files/'.$fileId;

        $this->as('bob')->get($url)->assertNotFound();
        $this->as('alice')->get($url)->assertOk();
        Storage::disk('local')->assertExists('law-comments/'.$created['id'].'/'.$fileId);
    }

    public function test_missing_document_returns_404_and_enforced_draft_stays_closed(): void
    {
        $this->withHeaders($this->headers())->getJson('/api/laws/missing_doc/comments')->assertNotFound();

        $draft = 'doc_cmt_draft_'.uniqid();
        $this->seedLaw($draft, 'ร่างที่ยังไม่เผยแพร่', '');
        config(['auth_ldap.enforced' => true]);

        $this->withHeaders($this->headers())->getJson('/api/laws/'.$draft.'/comments')->assertStatus(401);
        $this->withHeaders($this->headers())->getJson($this->uri())->assertOk();
    }

    public function test_admin_can_list_reply_change_visibility_and_archive(): void
    {
        $this->user('alice', 'Alice');
        $this->user('staff', 'กองกฎหมาย', true);

        $created = $this->as('alice')->post($this->uri(), [
            'type' => 'question',
            'body' => 'ติดต่อหน่วยงานใดได้บ้าง',
            'section_ref' => 'มาตรา 3',
            'visibility' => 'public',
        ])->assertCreated()->json('comment');

        $this->assertNotEmpty($created['code']);
        $commentId = $created['id'];

        $this->as('staff', true)->getJson('/api/admin/comments')
            ->assertOk()
            ->assertJsonPath('counts.pending', 1)
            ->assertJsonFragment(['id' => $commentId, 'document_title' => 'พระราชบัญญัติทดสอบ'])
            ->assertJsonPath('unit_groups.0.total', 1);

        $this->as('staff', true)->getJson('/api/admin/comments/'.$commentId)
            ->assertOk()
            ->assertJsonPath('comment.code', $created['code'])
            ->assertJsonPath('comment.body', 'ติดต่อหน่วยงานใดได้บ้าง');

        $this->as('staff', true)->post('/api/admin/comments/'.$commentId.'/reply', [
            'body' => 'ติดต่อกองกฎหมายได้โดยตรง',
            'visibility' => 'public',
            'forward_for_review' => '0',
            'as_draft' => '0',
        ])->assertOk()
            ->assertJsonPath('comment.status', 'answered')
            ->assertJsonPath('comment.reply.body', 'ติดต่อกองกฎหมายได้โดยตรง');
    }

    public function test_admin_can_forward_reply_to_multiple_units(): void
    {
        $this->user('alice', 'Alice');
        $this->user('staff', 'กองกฎหมาย', true);

        $created = $this->as('alice')->post($this->uri(), [
            'type' => 'question',
            'body' => 'ขอส่งต่อให้หลายหน่วยงาน',
            'visibility' => 'public',
        ])->assertCreated()->json('comment');
        $commentId = $created['id'];

        $units = $this->as('staff', true)->getJson('/api/admin/comments/'.$commentId)
            ->assertOk()
            ->json('units');
        $this->assertNotEmpty($units);
        $codes = array_values(array_filter(array_map(
            static fn (array $unit): string => (string) ($unit['code'] ?? ''),
            array_slice($units, 0, 2),
        )));
        $this->assertNotEmpty($codes);

        $this->as('staff', true)->post('/api/admin/comments/'.$commentId.'/reply', [
            'body' => 'ส่งให้หน่วยงานตรวจสอบก่อน',
            'forward_for_review' => '1',
            'as_draft' => '0',
        ])->assertStatus(422);

        $this->as('staff', true)->post('/api/admin/comments/'.$commentId.'/reply', [
            'body' => 'ส่งให้หน่วยงานตรวจสอบก่อน',
            'forward_for_review' => '1',
            'forward_unit_codes' => $codes,
            'as_draft' => '0',
        ])->assertOk()
            ->assertJsonPath('comment.status', 'pending')
            ->assertJsonPath('comment.replies.0.status', 'pending_review')
            ->assertJsonPath('comment.replies.0.forward_units.0.code', $codes[0]);

        $this->as('staff', true)->patchJson('/api/admin/comments/'.$commentId.'/visibility', [
            'visibility' => 'private',
            'reason' => 'ข้อมูลภายในหน่วยงาน',
        ])->assertOk()
            ->assertJsonPath('comment.visibility', 'private');

        $this->as('staff', true)->postJson('/api/admin/comments/'.$commentId.'/archive', [
            'reason' => 'ปิดงานแล้ว',
        ])->assertOk()
            ->assertJsonPath('comment.status', 'archived');

        $this->flushSession();
        $this->withHeaders($this->headers())->getJson($this->uri())
            ->assertOk()
            ->assertJsonPath('total', 0);
    }

    public function test_plain_user_cannot_access_admin_comments(): void
    {
        $this->user('alice', 'Alice');
        $this->as('alice')->getJson('/api/admin/comments')->assertStatus(403);
    }

    public function test_origin_and_forwarded_units_can_continue_internal_comment_thread(): void
    {
        $owner = $this->unitCodeByName('กองกฎหมาย');
        $guestUnit = $this->unitCodeByName('กองกลาง');
        app(ReviewStore::class)->setStatus($this->documentId, ['owner_unit_code' => $owner, 'status' => 'done']);

        $this->user('alice', 'Alice');
        $this->unitStaff('legal', 'เจ้าของกฎหมาย', $owner);
        $this->unitStaff('central', 'กองกลาง', $guestUnit);

        $created = $this->as('alice')->post($this->uri(), [
            'type' => 'question',
            'body' => 'ขอให้หน่วยงานที่เกี่ยวข้องช่วยดู',
            'visibility' => 'public',
        ])->assertCreated()->json('comment');
        $commentId = $created['id'];

        $this->asUnit('central', $guestUnit)->getJson('/api/admin/comments/'.$commentId)->assertNotFound();

        $this->asUnit('legal', $owner)->post('/api/admin/comments/'.$commentId.'/reply', [
            'body' => 'ส่งให้กองกลางช่วยตรวจ',
            'forward_for_review' => '1',
            'forward_unit_codes' => [$guestUnit],
            'as_draft' => '0',
        ])->assertOk()
            ->assertJsonPath('comment.status', 'pending')
            ->assertJsonPath('comment.comment_side', 'origin')
            ->assertJsonPath('comment.can_publish', true);

        $this->asUnit('central', $guestUnit)->getJson('/api/admin/comments')
            ->assertOk()
            ->assertJsonFragment(['id' => $commentId]);
        $this->asUnit('central', $guestUnit)->getJson('/api/admin/comments/'.$commentId)
            ->assertOk()
            ->assertJsonPath('comment.comment_side', 'forwarded')
            ->assertJsonPath('comment.can_publish', false)
            ->assertJsonPath('comment.can_archive', false);

        $this->asUnit('central', $guestUnit)->post('/api/admin/comments/'.$commentId.'/reply', [
            'body' => 'กองกลางเห็นด้วย ให้แก้ถ้อยคำมาตรา 3',
            'as_draft' => '0',
        ])->assertOk()
            ->assertJsonPath('comment.status', 'pending')
            ->assertJsonPath('comment.replies.0.body', 'กองกลางเห็นด้วย ให้แก้ถ้อยคำมาตรา 3')
            ->assertJsonPath('comment.replies.0.status', 'pending_review');

        $this->asUnit('legal', $owner)->post('/api/admin/comments/'.$commentId.'/reply', [
            'body' => 'รับความเห็นแล้ว จะเผยแพร่คำตอบ',
            'visibility' => 'public',
            'forward_for_review' => '0',
            'as_draft' => '0',
        ])->assertOk()
            ->assertJsonPath('comment.status', 'answered')
            ->assertJsonPath('comment.reply.body', 'รับความเห็นแล้ว จะเผยแพร่คำตอบ');

        $this->asUnit('central', $guestUnit)->postJson('/api/admin/comments/'.$commentId.'/archive', [
            'reason' => 'ไม่ใช่หน่วยงานต้นทาง',
        ])->assertStatus(403);

        $this->flushSession();
        $this->withHeaders($this->headers())->getJson($this->uri())
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.reply.body', 'รับความเห็นแล้ว จะเผยแพร่คำตอบ');
    }

    public function test_origin_and_forwarded_reply_drafts_do_not_overwrite_each_other(): void
    {
        $owner = $this->unitCodeByName('กองกฎหมาย');
        $guestUnit = $this->unitCodeByName('กองกลาง');
        app(ReviewStore::class)->setStatus($this->documentId, ['owner_unit_code' => $owner, 'status' => 'done']);

        $this->user('alice', 'Alice');
        $this->unitStaff('legal', 'เจ้าของกฎหมาย', $owner);
        $this->unitStaff('central', 'กองกลาง', $guestUnit);

        $created = $this->as('alice')->post($this->uri(), [
            'type' => 'question',
            'body' => 'ขอให้ทั้งสองฝั่งร่างคำตอบ',
            'visibility' => 'public',
        ])->assertCreated()->json('comment');
        $commentId = $created['id'];

        $this->asUnit('legal', $owner)->post('/api/admin/comments/'.$commentId.'/reply', [
            'body' => 'ส่งให้กองกลางช่วยตรวจ',
            'forward_for_review' => '1',
            'forward_unit_codes' => [$guestUnit],
            'as_draft' => '0',
        ])->assertOk();

        $this->asUnit('legal', $owner)->post('/api/admin/comments/'.$commentId.'/reply', [
            'body' => 'ร่างของหน่วยงานต้นทาง',
            'visibility' => 'private',
            'forward_for_review' => '0',
            'as_draft' => '1',
        ])->assertOk()
            ->assertJsonPath('comment.reply_draft.body', 'ร่างของหน่วยงานต้นทาง');

        $this->asUnit('central', $guestUnit)->post('/api/admin/comments/'.$commentId.'/reply', [
            'body' => 'ร่างของหน่วยงานที่ถูกส่งต่อ',
            'as_draft' => '1',
        ])->assertOk()
            ->assertJsonPath('comment.reply_draft.body', 'ร่างของหน่วยงานที่ถูกส่งต่อ');

        $this->asUnit('legal', $owner)->getJson('/api/admin/comments/'.$commentId)
            ->assertOk()
            ->assertJsonPath('comment.reply_draft.body', 'ร่างของหน่วยงานต้นทาง');

        $this->asUnit('central', $guestUnit)->getJson('/api/admin/comments/'.$commentId)
            ->assertOk()
            ->assertJsonPath('comment.reply_draft.body', 'ร่างของหน่วยงานที่ถูกส่งต่อ');

        $this->asUnit('legal', $owner)->post('/api/admin/comments/'.$commentId.'/reply', [
            'body' => 'ต้นทางส่งคำตอบแล้ว',
            'visibility' => 'private',
            'forward_for_review' => '0',
            'as_draft' => '0',
        ])->assertOk()
            ->assertJsonPath('comment.reply_draft', null);

        $this->asUnit('central', $guestUnit)->getJson('/api/admin/comments/'.$commentId)
            ->assertOk()
            ->assertJsonPath('comment.reply_draft.body', 'ร่างของหน่วยงานที่ถูกส่งต่อ');
    }

    public function test_staff_publish_sets_comment_visibility(): void
    {
        $this->user('alice', 'Alice');
        $this->user('bob', 'Bob');
        $this->user('staff', 'กองกฎหมาย', true);

        $created = $this->as('alice')->post($this->uri(), [
            'type' => 'question',
            'body' => 'ขอให้เจ้าหน้าที่กำหนดการเผยแพร่',
        ])->assertCreated()->json('comment');
        $this->assertSame('private', $created['visibility']);

        $this->as('staff', true)->post('/api/admin/comments/'.$created['id'].'/reply', [
            'body' => 'เผยแพร่คำตอบนี้',
            'visibility' => 'public',
            'forward_for_review' => '0',
            'as_draft' => '0',
        ])->assertOk()
            ->assertJsonPath('comment.status', 'answered')
            ->assertJsonPath('comment.visibility', 'public');

        $this->as('bob')->getJson($this->uri())
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.reply.body', 'เผยแพร่คำตอบนี้');
    }

    public function test_unit_filter_finds_comments_forwarded_to_that_unit(): void
    {
        $owner = $this->unitCodeByName('กองกฎหมาย');
        $guestUnit = $this->unitCodeByName('กองกลาง');
        $otherUnit = $this->unitCodeByName('กองคลังและทรัพย์สิน');
        app(ReviewStore::class)->setStatus($this->documentId, ['owner_unit_code' => $owner, 'status' => 'done']);

        $this->user('alice', 'Alice');
        $this->user('staff', 'กองกฎหมาย', true);
        $this->unitStaff('legal', 'เจ้าของกฎหมาย', $owner);
        $this->unitStaff('central', 'กองกลาง', $guestUnit);

        $created = $this->as('alice')->post($this->uri(), [
            'type' => 'question',
            'body' => 'ขอให้กองกลางช่วยตรวจ',
            'visibility' => 'public',
        ])->assertCreated()->json('comment');
        $commentId = $created['id'];

        $this->asUnit('legal', $owner)->post('/api/admin/comments/'.$commentId.'/reply', [
            'body' => 'ส่งให้กองกลางช่วยตรวจ',
            'forward_for_review' => '1',
            'forward_unit_codes' => [$guestUnit],
            'as_draft' => '0',
        ])->assertOk();

        $this->flushSession();
        $superFiltered = $this->as('staff', true)->getJson('/api/admin/comments?unit='.$guestUnit)
            ->assertOk()
            ->assertJsonFragment(['id' => $commentId])
            ->json();
        $superUnitCodes = array_map(static fn (array $unit): string => (string) ($unit['code'] ?? ''), $superFiltered['units'] ?? []);
        $this->assertContains($guestUnit, $superUnitCodes);
        $this->assertContains($owner, $superUnitCodes);

        $this->as('staff', true)->getJson('/api/admin/comments?unit='.$owner)
            ->assertOk()
            ->assertJsonFragment(['id' => $commentId]);

        $this->as('staff', true)->getJson('/api/admin/comments?unit='.$otherUnit)
            ->assertOk()
            ->assertJsonMissing(['id' => $commentId]);

        $centralFiltered = $this->asUnit('central', $guestUnit)->getJson('/api/admin/comments?unit='.$guestUnit)
            ->assertOk()
            ->assertJsonFragment(['id' => $commentId])
            ->json();
        $centralUnitCodes = array_map(static fn (array $unit): string => (string) ($unit['code'] ?? ''), $centralFiltered['units'] ?? []);
        $this->assertContains($guestUnit, $centralUnitCodes);
        $this->assertNotContains($owner, $centralUnitCodes);
    }

    public function test_law_visibility_group_can_manage_comments(): void
    {
        $owner = $this->unitCodeByName('กองกฎหมาย');
        $viewerUnit = $this->unitCodeByName('กองกลาง');
        $group = app(PermissionStore::class)->createGroup([
            'name' => 'กลุ่มเห็นกฎหมายทดสอบ',
            'unit_ids' => [$viewerUnit],
            'user_ids' => [],
        ]);
        app(ReviewStore::class)->writeReviewDocument($this->documentId, [
            'document_id' => $this->documentId,
            'source_file' => 'law.docx',
            'source_type' => 'docx',
            'language' => 'th',
            'summary' => ['page_count' => 1, 'block_count' => 1, 'review_required_count' => 0],
            'law_meta' => [
                'title' => 'พระราชบัญญัติทดสอบ',
                'published_date' => '2024-01-01',
                'access_scope' => 'private',
                'permission_group_ids' => [$group['id']],
            ],
            'pages' => [[
                'page_no' => 1,
                'blocks' => [[
                    'block_id' => 'p1-b0001',
                    'type' => 'title',
                    'reading_order' => 1,
                    'raw_text' => 'พระราชบัญญัติทดสอบ',
                    'normalized_text' => 'พระราชบัญญัติทดสอบ',
                    'ai_suggested_text' => 'พระราชบัญญัติทดสอบ',
                    'approved_text' => 'พระราชบัญญัติทดสอบ',
                    'confidence' => 1.0,
                    'needs_review' => false,
                    'flags' => [],
                    'meta' => ['layout' => ['tabs' => []], 'formatting' => []],
                ]],
            ]],
        ]);
        app(ReviewStore::class)->setStatus($this->documentId, ['owner_unit_code' => $owner, 'status' => 'done']);

        $this->unitStaff('legal', 'เจ้าของกฎหมาย', $owner);
        $this->unitStaff('central', 'กองกลาง', $viewerUnit);
        $this->asUnit('legal', $owner)->post($this->uri(), [
            'type' => 'question',
            'body' => 'กลุ่มที่เห็นกฎหมายจัดการได้ไหม',
            'visibility' => 'public',
        ])->assertCreated();

        $this->asUnit('central', $viewerUnit)->getJson('/api/admin/comments')
            ->assertOk()
            ->assertJsonPath('counts.pending', 1);
    }

    private function seedLaw(string $id, string $title, string $publishedDate): void
    {
        app(ReviewStore::class)->writeReviewDocument($id, [
            'document_id' => $id,
            'source_file' => 'law.docx',
            'source_type' => 'docx',
            'language' => 'th',
            'summary' => ['page_count' => 1, 'block_count' => 1, 'review_required_count' => 0],
            'law_meta' => [
                'title' => $title,
                'published_date' => $publishedDate,
                'access_scope' => 'public',
            ],
            'pages' => [[
                'page_no' => 1,
                'blocks' => [[
                    'block_id' => 'p1-b0001',
                    'type' => 'title',
                    'reading_order' => 1,
                    'raw_text' => $title,
                    'normalized_text' => $title,
                    'ai_suggested_text' => $title,
                    'approved_text' => $title,
                    'confidence' => 1.0,
                    'needs_review' => false,
                    'flags' => [],
                    'meta' => ['layout' => ['tabs' => []], 'formatting' => []],
                ]],
            ]],
        ]);
    }

    private function user(string $username, string $name, bool $super = false): void
    {
        app('mongo.blob.users')->write(MongoUserStore::KIND, $username, [
            'username' => $username,
            'name' => $name,
            'email' => $username.'@example.com',
            'is_super_admin' => $super,
            'is_disabled' => false,
            'memberships' => [],
        ]);
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return [
            'Referer' => 'http://localhost:8500/law/'.$this->documentId,
            'Accept' => 'application/json',
        ];
    }

    private function as(string $username, bool $asSuper = false): self
    {
        $session = ['auth_username' => $username];
        if ($asSuper) {
            $session[CurrentUser::ACTING_MODE_KEY] = 'super_admin';
        }

        return $this->withSession($session)->withHeaders($this->headers());
    }

    private function unitStaff(string $username, string $name, string $unitCode): void
    {
        app('mongo.blob.users')->write(MongoUserStore::KIND, $username, [
            'username' => $username,
            'name' => $name,
            'email' => $username.'@example.com',
            'is_super_admin' => false,
            'is_disabled' => false,
            'memberships' => [MongoUserStore::membership($unitCode, MongoUserStore::ROLE_INNER_ADMIN)],
        ]);
    }

    private function asUnit(string $username, string $unitCode): self
    {
        return $this->withSession([
            CurrentUser::SESSION_KEY => $username,
            CurrentUser::ACTIVE_UNIT_KEY => $unitCode,
            CurrentUser::ACTING_MODE_KEY => 'unit',
        ])->withHeaders($this->headers());
    }

    private function unitCodeByName(string $name): string
    {
        foreach (app(UnitStore::class)->all() as $unit) {
            if (($unit['name'] ?? '') === $name) {
                return (string) $unit['code'];
            }
        }

        $this->fail('ไม่พบหน่วยงาน '.$name);
    }

    private function uri(?string $commentId = null): string
    {
        $uri = '/api/laws/'.$this->documentId.'/comments';

        return $commentId === null ? $uri : $uri.'/'.$commentId;
    }
}
