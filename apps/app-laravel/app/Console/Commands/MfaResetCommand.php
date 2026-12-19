<?php

namespace App\Console\Commands;

use App\Services\Audit\AuditLogger;
use App\Services\Auth\MfaService;
use App\Services\Auth\MongoUserStore;
use Illuminate\Console\Command;

class MfaResetCommand extends Command
{
    protected $signature = 'mfa:reset {username : ชื่อผู้ใช้ LDAP}';

    protected $description = 'รีเซ็ตแอปยืนยันตัวตนของผู้ใช้ (ต้องตั้งค่าใหม่ตอนเข้าสู่ระบบครั้งถัดไป)';

    public function handle(MongoUserStore $users, MfaService $mfa): int
    {
        $username = MongoUserStore::key((string) $this->argument('username'));
        if ($users->find($username) === null) {
            $this->error('ไม่พบผู้ใช้: '.$username);

            return self::FAILURE;
        }

        $mfa->reset($username);
        app(AuditLogger::class)->record('mfa_reset', 'user', $username, 'รีเซ็ตแอปยืนยันตัวตนด้วยคำสั่งเซิร์ฟเวอร์', [], $username);
        $this->info('รีเซ็ตแอปยืนยันตัวตนของ '.$username.' แล้ว');

        return self::SUCCESS;
    }
}
