<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Auth\CurrentUser;
use App\Services\Auth\MfaService;
use App\Services\Auth\MongoUserStore;
use App\Services\Buu\BuuApiException;
use App\Services\Buu\BuuLdapService;
use App\Services\Buu\UmsPersonService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

class AuthController extends Controller
{
    public function __construct(
        private readonly BuuLdapService $ldap,
        private readonly UmsPersonService $ums,
        private readonly MongoUserStore $users,
        private readonly CurrentUser $currentUser,
        private readonly MfaService $mfa,
    ) {}

    public const MFA_DAY_COOKIE = 'lawspace_mfa_day';

    public const MFA_PENDING_KEY = 'auth_mfa_pending';

    public const MFA_SECRET_KEY = 'auth_mfa_secret';

    private const MFA_PENDING_SECONDS = 300;

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'max:64'],
            'password' => ['required', 'string', 'max:255'],
        ], [
            'username.required' => 'กรุณากรอกชื่อผู้ใช้',
            'password.required' => 'กรุณากรอกรหัสผ่าน',
            'username.max' => 'ชื่อผู้ใช้ยาวเกินกำหนด',
            'password.max' => 'รหัสผ่านยาวเกินกำหนด',
        ]);

        if (! $request->hasSession()) {
            return response()->json(['message' => 'ไม่สามารถเริ่มเซสชันได้ กรุณาโหลดหน้าเว็บใหม่'], 419);
        }

        $username = MongoUserStore::key($data['username']);
        $throttleKey = 'auth-login|'.$username.'|'.$request->ip();
        $maxAttempts = (int) config('auth_ldap.login_max_attempts', 5);

        if (RateLimiter::tooManyAttempts($throttleKey, $maxAttempts)) {
            $this->audit($username, 'throttled', $request);

            return response()
                ->json(['message' => 'พยายามเข้าสู่ระบบบ่อยเกินไป กรุณารอสักครู่แล้วลองใหม่'], 429)
                ->header('Retry-After', (string) RateLimiter::availableIn($throttleKey));
        }
        RateLimiter::hit($throttleKey, (int) config('auth_ldap.login_decay_seconds', 60));

        try {
            $result = $this->ldap->login($username, $data['password']);
        } catch (BuuApiException $exception) {
            if ($this->isInvalidCredentials($exception)) {
                $this->audit($username, 'invalid_credentials', $request);

                return response()->json(['message' => 'ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง'], 401);
            }

            return $this->unavailable($username, $request);
        } catch (ConnectionException) {
            return $this->unavailable($username, $request);
        }

        $fullname = is_string($result['fullname'] ?? null) ? trim($result['fullname']) : '';
        if ($result === []) {
            $this->audit($username, 'invalid_credentials', $request);

            return response()->json(['message' => 'ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง'], 401);
        }

        $person = $this->ums->findByLogin($username, $fullname);
        $email = is_string($result['email'] ?? null) ? trim($result['email']) : '';

        RateLimiter::clear($throttleKey);

        return $this->completeLogin($request, $username, ['name' => $fullname, 'email' => $email], $person);
    }

    public function config(): JsonResponse
    {
        return response()->json(['dev_login' => (bool) config('auth_ldap.dev_login')]);
    }

    public function devLogin(Request $request): JsonResponse
    {
        abort_unless(config('auth_ldap.dev_login'), 404);
        $data = $request->validate(['username' => ['string', 'max:64']], [
            'username.string' => 'ชื่อผู้ใช้ไม่ถูกต้อง',
            'username.max' => 'ชื่อผู้ใช้ยาวเกินกำหนด',
        ]);
        $username = MongoUserStore::key($data['username'] ?? '');
        abort_if($username === '', 422, 'กรุณากรอกชื่อผู้ใช้');
        Log::channel('auth')->warning('auth.dev_login', ['username' => $username, 'ip' => $request->ip()]);
        if (! $request->hasSession()) {
            return response()->json(['message' => 'ไม่สามารถเริ่มเซสชันได้ กรุณาโหลดหน้าเว็บใหม่'], 419);
        }
        try {
            $person = $this->ums->findByLogin($username, '');
        } catch (\Throwable $exception) {
            Log::channel('auth')->warning('auth.dev_login.ums_unavailable', ['username' => $username]);
            $person = null;
        }

        return $this->completeLogin($request, $username, ['name' => $person['name'] ?? $username], $person, false);
    }

    public function mfaVerify(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:32'],
            'recovery' => ['sometimes', 'boolean'],
        ], [
            'code.required' => 'กรุณากรอกรหัสยืนยัน',
            'code.max' => 'รหัสยืนยันยาวเกินกำหนด',
        ]);

        $username = $this->pendingUsername($request);
        if ($username === null) {
            return response()->json(['message' => 'หมดเวลายืนยันตัวตน กรุณาเข้าสู่ระบบใหม่', 'restart' => true], 401);
        }

        $user = $this->users->find($username);
        if (! $this->mfa->enrolled($user)) {
            return response()->json(['message' => 'บัญชีนี้ยังไม่ได้ตั้งค่าแอปยืนยันตัวตน'], 409);
        }

        $throttleKey = 'auth-mfa|'.$username.'|'.$request->ip();
        $maxAttempts = (int) config('auth_ldap.mfa_max_attempts', 5);
        if (RateLimiter::tooManyAttempts($throttleKey, $maxAttempts)) {
            $request->session()->forget(self::MFA_PENDING_KEY);
            $this->mfaAudit($username, 'mfa_verify', 'throttled');

            return response()
                ->json(['message' => 'กรอกรหัสผิดบ่อยเกินไป กรุณารอสักครู่แล้วเข้าสู่ระบบใหม่', 'restart' => true], 429)
                ->header('Retry-After', (string) RateLimiter::availableIn($throttleKey));
        }

        $recovery = (bool) ($data['recovery'] ?? false);
        $valid = $recovery
            ? $this->mfa->verifyRecoveryCode($username, $data['code'])
            : $this->mfa->verifyCode($username, $data['code']);

        if (! $valid) {
            RateLimiter::hit($throttleKey, (int) config('auth_ldap.mfa_decay_seconds', 300));
            $this->mfaAudit($username, 'mfa_verify', 'failed');

            return response()->json(['message' => $recovery ? 'รหัสสำรองไม่ถูกต้องหรือถูกใช้ไปแล้ว' : 'รหัสยืนยันไม่ถูกต้อง'], 422);
        }

        RateLimiter::clear($throttleKey);
        $this->mfaAudit($username, $recovery ? 'mfa_recovery_used' : 'mfa_verify', 'success');

        return $this->finishLogin($request, $username, true);
    }

    public function mfaSetup(Request $request): JsonResponse
    {
        $request->validate(['current_code' => ['sometimes', 'nullable', 'string', 'max:32']]);

        [$username, $pending] = $this->mfaActor($request);
        if ($username === null) {
            return response()->json(['message' => 'หมดเวลายืนยันตัวตน กรุณาเข้าสู่ระบบใหม่', 'restart' => true], 401);
        }

        $enrolled = $this->mfa->enrolled($this->users->find($username));
        if ($enrolled && ($pending || ! $this->mfa->verifyCode($username, (string) $request->input('current_code', '')))) {
            return response()->json(['message' => $pending ? 'บัญชีนี้ตั้งค่าแอปยืนยันตัวตนแล้ว' : 'กรุณากรอกรหัสปัจจุบันจากแอปก่อนเปลี่ยนเครื่อง'], 422);
        }

        $secret = $this->mfa->newSecret();
        $request->session()->put(self::MFA_SECRET_KEY, Crypt::encryptString($secret));

        return response()->json(['secret' => $secret, 'qr_svg' => $this->mfa->qrSvg($username, $secret)]);
    }

    public function mfaEnable(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:32']], [
            'code.required' => 'กรุณากรอกรหัสยืนยัน',
            'code.max' => 'รหัสยืนยันยาวเกินกำหนด',
        ]);

        [$username, $pending] = $this->mfaActor($request);
        $stored = $request->session()->get(self::MFA_SECRET_KEY);
        if ($username === null) {
            return response()->json(['message' => 'หมดเวลายืนยันตัวตน กรุณาเข้าสู่ระบบใหม่', 'restart' => true], 401);
        }
        if (! is_string($stored)) {
            return response()->json(['message' => 'หมดเวลาตั้งค่า กรุณาเริ่มใหม่'], 409);
        }

        $throttleKey = 'auth-mfa|'.$username.'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($throttleKey, (int) config('auth_ldap.mfa_max_attempts', 5))) {
            return response()
                ->json(['message' => 'กรอกรหัสผิดบ่อยเกินไป กรุณารอสักครู่แล้วลองใหม่'], 429)
                ->header('Retry-After', (string) RateLimiter::availableIn($throttleKey));
        }

        $codes = $this->mfa->enroll($username, Crypt::decryptString($stored), $data['code']);
        if ($codes === null) {
            RateLimiter::hit($throttleKey, (int) config('auth_ldap.mfa_decay_seconds', 300));

            return response()->json(['message' => 'รหัสยืนยันไม่ถูกต้อง กรุณาตรวจเวลาในมือถือแล้วลองใหม่'], 422);
        }

        RateLimiter::clear($throttleKey);
        $request->session()->forget(self::MFA_SECRET_KEY);
        $this->mfaAudit($username, 'mfa_enabled', 'success');

        if ($pending) {
            $response = $this->finishLogin($request, $username, true);
            $response->setData(array_merge($response->getData(true), ['recovery_codes' => $codes]));

            return $response;
        }

        return response()->json(['recovery_codes' => $codes])->withCookie(Cookie::forget(self::MFA_DAY_COOKIE));
    }

    /** @return array{0: ?string, 1: bool} [username, isPendingLogin] */
    private function mfaActor(Request $request): array
    {
        $pending = $this->pendingUsername($request);
        if ($pending !== null) {
            return [$pending, true];
        }

        $user = $this->currentUser->user($request);

        return [is_string($user['username'] ?? null) ? $user['username'] : null, false];
    }

    private function completeLogin(Request $request, string $username, array $profile, ?array $person, bool $checkMfa = true): JsonResponse
    {
        $user = $this->users->upsertFromLogin(
            $username,
            $profile,
            $person,
            in_array($username, (array) config('auth_ldap.super_admins', []), true),
        );

        if (($user['is_disabled'] ?? false) === true) {
            $this->audit($username, 'disabled', $request);

            return response()->json(['message' => 'บัญชีนี้ถูกปิดการใช้งาน'], 403);
        }

        if ($checkMfa && $this->mfa->enforced()) {
            $enrolled = $this->mfa->enrolled($user);
            if ($enrolled && $this->hasValidDayCookie($request, $username, $user)) {
                return $this->finishLogin($request, $username, false);
            }

            $request->session()->put(self::MFA_PENDING_KEY, ['username' => $username, 'at' => time()]);

            return response()->json(['mfa_required' => $enrolled, 'mfa_setup_required' => ! $enrolled]);
        }

        return $this->finishLogin($request, $username, false);
    }

    private function finishLogin(Request $request, string $username, bool $issueDayCookie): JsonResponse
    {
        $this->currentUser->login($request, $username);
        $request->session()->forget(self::MFA_PENDING_KEY);
        $this->audit($username, 'success', $request);

        $response = response()->json($this->currentUser->payload($this->currentUser->user($request), $request));
        if ($issueDayCookie) {
            [$token, $expires] = $this->mfa->issueDayToken($username);
            $response->withCookie(Cookie::make(
                self::MFA_DAY_COOKIE,
                $username.'|'.$token,
                max(1, (int) ceil(Carbon::now()->diffInSeconds($expires, false) / 60)),
                '/',
                null,
                $request->isSecure(),
                true,
                false,
                'lax',
            ));
        }

        return $response;
    }

    private function pendingUsername(Request $request): ?string
    {
        $pending = $request->hasSession() ? $request->session()->get(self::MFA_PENDING_KEY) : null;
        if (! is_array($pending) || ! is_string($pending['username'] ?? null)
            || time() - (int) ($pending['at'] ?? 0) > self::MFA_PENDING_SECONDS) {
            return null;
        }

        return $pending['username'];
    }

    /** @return array{0: string, 1: string}|null [username, token] */
    private function dayCookie(Request $request): ?array
    {
        $value = $request->cookie(self::MFA_DAY_COOKIE);
        if (! is_string($value) || ! str_contains($value, '|')) {
            return null;
        }
        [$cookieUser, $token] = explode('|', $value, 2);

        return [MongoUserStore::key($cookieUser), $token];
    }

    private function hasValidDayCookie(Request $request, string $username, array $user): bool
    {
        $cookie = $this->dayCookie($request);

        return $cookie !== null && $cookie[0] === $username && $this->mfa->validDayToken($user, $cookie[1]);
    }

    private function mfaAudit(string $username, string $action, string $result): void
    {
        $messages = [
            'mfa_verify' => 'ยืนยันตัวตนด้วยแอป',
            'mfa_recovery_used' => 'ยืนยันตัวตนด้วยรหัสสำรอง',
            'mfa_enabled' => 'ตั้งค่าแอปยืนยันตัวตน',
        ];
        app(\App\Services\Audit\AuditLogger::class)->record($action, 'auth', $username, $messages[$action] ?? $action, [], $username, null, ['result' => $result === 'success' ? 'success' : 'failed']);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $this->currentUser->user($request);
        if ($user === null) {
            return response()->json([
                'message' => 'กรุณาเข้าสู่ระบบ',
                'auth_enforced' => (bool) config('auth_ldap.enforced'),
            ], 401);
        }

        return response()->json($this->currentUser->payload($user, $request));
    }

    public function activeUnit(Request $request, \App\Services\MasterData\UnitStore $units): JsonResponse
    {
        $user = $this->currentUser->user($request);
        abort_if($user === null, 401, 'กรุณาเข้าสู่ระบบ');
        $data = $request->validate([
            'mode' => ['sometimes', 'string', 'in:super_admin,user'],
            'unit_code' => ['sometimes', 'string', 'regex:/^DEP[0-9]{3}$/'],
        ], [
            'unit_code.string' => 'รหัสหน่วยงานไม่ถูกต้อง',
            'unit_code.regex' => 'รหัสหน่วยงานไม่ถูกต้อง',
            'mode.in' => 'บทบาทไม่ถูกต้อง',
            'mode.string' => 'บทบาทไม่ถูกต้อง',
        ]);
        abort_if(isset($data['mode']) === isset($data['unit_code']), 422, 'กรุณาเลือกบทบาทการใช้งานเพียงรายการเดียว');
        $before = ['acting_mode' => $request->session()->get(CurrentUser::ACTING_MODE_KEY)];
        if (($data['mode'] ?? null) === 'user') {
            $request->session()->forget(CurrentUser::ACTIVE_UNIT_KEY);
            $request->session()->put(CurrentUser::ACTING_MODE_KEY, 'user');
        } elseif (($data['mode'] ?? null) === 'super_admin') {
            abort_unless($user['can_act_as_super_admin'] ?? false, 403, 'ไม่มีสิทธิ์ใช้งานในบทบาท Super Admin');
            $request->session()->forget(CurrentUser::ACTIVE_UNIT_KEY);
            $request->session()->put(CurrentUser::ACTING_MODE_KEY, 'super_admin');
        } else {
            abort_unless(in_array($data['unit_code'], array_column((array) ($user['memberships'] ?? []), 'unit_code'), true), 403, 'ไม่มีสิทธิ์เลือกหน่วยงานนี้');
            $unit = $units->find($data['unit_code']);
            abort_if($unit === null || ! $unit['is_active'], 422, 'ไม่พบหน่วยงานหรือหน่วยงานถูกปิดใช้งาน');
            $request->session()->put(CurrentUser::ACTIVE_UNIT_KEY, $unit['code']);
            $request->session()->put(CurrentUser::ACTING_MODE_KEY, $unit['code']);
        }
        app(\App\Services\Audit\AuditLogger::class)->record('role_switch', 'auth', $user['username'], 'เลือกบทบาทการใช้งาน', [], $user['username'], null,
            ['before' => $before, 'after' => ['acting_mode' => $request->session()->get(CurrentUser::ACTING_MODE_KEY)]]);

        return response()->json($this->currentUser->payload($this->currentUser->user($request), $request));
    }

    public function logout(Request $request): Response
    {
        app(\App\Services\Audit\AuditLogger::class)->record('logout', 'auth', $this->currentUser->user($request)['username'] ?? '', 'ออกจากระบบ');
        $cookie = $this->dayCookie($request);
        if ($cookie !== null) {
            $this->mfa->revokeDayToken($cookie[0], $cookie[1]);
        }
        $this->currentUser->logout($request);

        return response()->noContent()->withCookie(Cookie::forget(self::MFA_DAY_COOKIE));
    }

    private function isInvalidCredentials(BuuApiException $exception): bool
    {
        $body = $exception->responseBody;

        return $exception->statusCode === 400
            || (is_array($body) && ($body['status'] ?? null) === 'fail');
    }

    private function unavailable(string $username, Request $request): JsonResponse
    {
        $this->audit($username, 'unavailable', $request);

        return response()->json(['message' => 'ระบบยืนยันตัวตนของมหาวิทยาลัยไม่พร้อมใช้งาน'], 503);
    }

    private function audit(string $username, string $result, Request $request): void
    {
        app(\App\Services\Audit\AuditLogger::class)->record($result === 'success' ? 'login' : 'login_failed', 'auth', $username, $result === 'success' ? 'เข้าสู่ระบบ' : 'เข้าสู่ระบบไม่สำเร็จ', [], $username, null, ['result' => $result === 'success' ? 'success' : 'failed']);
        Log::channel('auth')->info('auth.login', [
            'username' => $username,
            'result' => $result,
            'ip' => $request->ip(),
        ]);
    }
}
