<?php

namespace App\Services\Auth;

use App\Services\Storage\MongoBlobStore;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * TOTP (authenticator app) second factor, stored on the user blob.
 * Fields: mfa_secret (encrypted), mfa_enabled_at, mfa_last_step,
 * mfa_recovery_codes (hashed), mfa_day_tokens (hashed, same-day login skip).
 */
class MfaService
{
    private const RECOVERY_CODE_COUNT = 8;

    private const MAX_DAY_TOKENS = 10;

    private const TIMEZONE = 'Asia/Bangkok';

    private const FIELDS = ['mfa_secret', 'mfa_enabled_at', 'mfa_last_step', 'mfa_recovery_codes', 'mfa_day_tokens'];

    public function __construct(private readonly MongoBlobStore $blobs, private readonly Google2FA $totp) {}

    public function enforced(): bool
    {
        return (bool) config('auth_ldap.mfa_enforced', false);
    }

    /** @param array<string, mixed>|null $user */
    public function enrolled(?array $user): bool
    {
        return $user !== null && ! empty($user['mfa_secret']) && ! empty($user['mfa_enabled_at']);
    }

    public function newSecret(): string
    {
        return $this->totp->generateSecretKey();
    }

    public function qrSvg(string $username, string $secret): string
    {
        $uri = $this->totp->getQRCodeUrl((string) config('auth_ldap.mfa_issuer', 'LAWSPACE'), $username, $secret);
        $writer = new Writer(new ImageRenderer(new RendererStyle(224, 1), new SvgImageBackEnd));

        return $writer->writeString($uri);
    }

    /** Confirm the first code against a pending secret and activate MFA. Returns plain recovery codes, or null. */
    public function enroll(string $username, string $secret, string $code): ?array
    {
        $step = $this->totp->verifyKeyNewer($secret, $this->digits($code), 0, 1);
        if ($step === false) {
            return null;
        }

        $plain = $this->generateRecoveryCodes();
        $hashed = array_map(static fn (string $c): string => Hash::make($c), $plain);

        $this->update($username, function (array &$data) use ($secret, $step, $hashed): void {
            $data['mfa_secret'] = Crypt::encryptString($secret);
            $data['mfa_enabled_at'] = Carbon::now()->toIso8601String();
            $data['mfa_last_step'] = (int) $step;
            $data['mfa_recovery_codes'] = $hashed;
            $data['mfa_day_tokens'] = [];
        });

        return $plain;
    }

    /** Verify a TOTP code for an enrolled user; a code is accepted only once. */
    public function verifyCode(string $username, string $code): bool
    {
        $accepted = false;
        $digits = $this->digits($code);

        $this->update($username, function (array &$data) use ($digits, &$accepted): void {
            $accepted = false;
            if (empty($data['mfa_secret'])) {
                return;
            }
            $secret = Crypt::decryptString((string) $data['mfa_secret']);
            $step = $this->totp->verifyKeyNewer($secret, $digits, (int) ($data['mfa_last_step'] ?? 0), 1);
            if ($step !== false) {
                $data['mfa_last_step'] = (int) $step;
                $accepted = true;
            }
        });

        return $accepted;
    }

    public function verifyRecoveryCode(string $username, string $code): bool
    {
        $accepted = false;
        $normalized = strtolower(trim($code));

        $this->update($username, function (array &$data) use ($normalized, &$accepted): void {
            $accepted = false;
            $codes = array_values((array) ($data['mfa_recovery_codes'] ?? []));
            foreach ($codes as $index => $hash) {
                if (Hash::check($normalized, (string) $hash)) {
                    unset($codes[$index]);
                    $data['mfa_recovery_codes'] = array_values($codes);
                    $accepted = true;

                    return;
                }
            }
        });

        return $accepted;
    }

    public function recoveryCodesLeft(?array $user): int
    {
        return count((array) ($user['mfa_recovery_codes'] ?? []));
    }

    /** Remove the second factor and every remembered-day token. */
    public function reset(string $username): void
    {
        $this->update($username, function (array &$data): void {
            foreach (self::FIELDS as $field) {
                unset($data[$field]);
            }
        });
    }

    /** Create a token valid until midnight (Asia/Bangkok) today. Returns [plain token, expiry]. */
    public function issueDayToken(string $username): array
    {
        $token = Str::random(48);
        $expires = Carbon::now(self::TIMEZONE)->endOfDay();

        $this->update($username, function (array &$data) use ($token, $expires): void {
            $tokens = $this->liveTokens((array) ($data['mfa_day_tokens'] ?? []));
            $tokens[] = ['hash' => hash('sha256', $token), 'expires_at' => $expires->getTimestamp()];
            $data['mfa_day_tokens'] = array_slice($tokens, -self::MAX_DAY_TOKENS);
        });

        return [$token, $expires];
    }

    public function validDayToken(?array $user, string $token): bool
    {
        if ($user === null || $token === '' || ! $this->enrolled($user)) {
            return false;
        }

        $hash = hash('sha256', $token);
        foreach ($this->liveTokens((array) ($user['mfa_day_tokens'] ?? [])) as $entry) {
            if (hash_equals((string) $entry['hash'], $hash)) {
                return true;
            }
        }

        return false;
    }

    public function revokeDayToken(string $username, string $token): void
    {
        if ($token === '') {
            return;
        }

        $hash = hash('sha256', $token);
        $this->update($username, function (array &$data) use ($hash): void {
            $data['mfa_day_tokens'] = array_values(array_filter(
                $this->liveTokens((array) ($data['mfa_day_tokens'] ?? [])),
                static fn (array $entry): bool => ! hash_equals((string) $entry['hash'], $hash),
            ));
        });
    }

    public function revokeAllDayTokens(string $username): void
    {
        $this->update($username, function (array &$data): void {
            $data['mfa_day_tokens'] = [];
        });
    }

    /** @return list<string> */
    private function generateRecoveryCodes(): array
    {
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODE_COUNT; $i++) {
            $codes[] = strtolower(Str::random(5).'-'.Str::random(5));
        }

        return $codes;
    }

    /**
     * @param  array<int, mixed>  $tokens
     * @return list<array{hash: string, expires_at: int}>
     */
    private function liveTokens(array $tokens): array
    {
        $now = time();

        return array_values(array_filter(
            array_map(static fn ($entry): array => (array) $entry, $tokens),
            static fn (array $entry): bool => isset($entry['hash'], $entry['expires_at']) && (int) $entry['expires_at'] > $now,
        ));
    }

    private function digits(string $code): string
    {
        return preg_replace('/\D+/', '', $code) ?? '';
    }

    /** @param callable(array<string, mixed> &): void $mutate */
    private function update(string $username, callable $mutate): void
    {
        $key = MongoUserStore::key($username);
        if (! $this->blobs->exists(MongoUserStore::KIND, $key)) {
            return;
        }

        $this->blobs->withLock(MongoUserStore::KIND, $key, function (array &$data) use ($mutate): void {
            $mutate($data);
        });
    }
}
