<template>
  <div class="mfa-challenge" data-testid="mfa-challenge">
    <template v-if="step === 'recovery'">
      <p class="text-subtitle-1 font-weight-bold mb-2">เก็บรหัสสำรองไว้</p>
      <p class="mb-3">ใช้เข้าสู่ระบบเมื่อไม่มีมือถือ ใช้ได้รหัสละครั้งเดียว และจะแสดงเพียงครั้งนี้</p>
      <v-sheet border rounded="lg" class="pa-3 mb-3 mfa-challenge__codes" data-testid="mfa-recovery-codes">
        <code v-for="code in recoveryCodes" :key="code">{{ code }}</code>
      </v-sheet>
      <div class="d-flex flex-wrap ga-2">
        <v-btn variant="outlined" prepend-icon="mdi-content-copy" @click="copyCodes">{{ copied ? 'คัดลอกแล้ว' : 'คัดลอกรหัสสำรอง' }}</v-btn>
        <v-spacer />
        <v-btn color="primary" data-testid="mfa-recovery-done" @click="finish">ฉันเก็บรหัสสำรองแล้ว</v-btn>
      </div>
    </template>

    <template v-else>
      <v-alert v-if="errorMessage" type="error" variant="tonal" density="compact" class="mb-4" data-testid="mfa-error">{{ errorMessage }}</v-alert>

      <template v-if="mode === 'setup'">
        <p class="text-subtitle-1 font-weight-bold mb-2">ตั้งค่าแอปยืนยันตัวตน</p>
        <ol class="mfa-challenge__steps mb-3">
          <li>ติดตั้งแอป Google Authenticator หรือ Microsoft Authenticator บนมือถือ</li>
          <li>เลือกเพิ่มบัญชี แล้วสแกน QR ด้านล่าง</li>
          <li>กรอกรหัส 6 หลักที่แอปแสดง</li>
        </ol>
        <div v-if="setupLoading" class="d-flex justify-center py-6"><v-progress-circular indeterminate color="primary" /></div>
        <template v-else-if="qrSvg">
          <div class="mfa-challenge__qr mb-2" data-testid="mfa-qr" v-html="qrSvg" />
          <p class="text-body-2 mb-4">สแกนไม่ได้ ให้พิมพ์รหัสนี้ในแอป: <code class="mfa-challenge__secret">{{ secret }}</code></p>
        </template>
      </template>
      <p v-else class="mb-3">{{ useRecovery ? 'กรอกรหัสสำรองที่ได้รับตอนตั้งค่า' : 'กรอกรหัส 6 หลักจากแอปยืนยันตัวตนในมือถือ' }}</p>

      <v-form v-if="mode === 'verify' || qrSvg" @submit.prevent="submit">
        <v-text-field
          v-if="useRecovery"
          v-model="code"
          label="รหัสสำรอง"
          variant="outlined"
          density="comfortable"
          autocomplete="one-time-code"
          autocapitalize="none"
          spellcheck="false"
          :disabled="loading"
          autofocus
          class="mb-3"
          data-testid="mfa-recovery-input"
        />
        <v-otp-input
          v-else
          v-model="code"
          type="number"
          length="6"
          variant="outlined"
          :disabled="loading"
          autofocus
          class="mb-3"
          data-testid="mfa-otp"
          @finish="submit"
        />
        <v-btn block type="submit" color="primary" size="large" rounded="lg" variant="flat" :loading="loading" :disabled="!canSubmit" data-testid="mfa-submit">
          {{ mode === 'setup' ? 'ยืนยันและเปิดใช้งาน' : 'ยืนยัน' }}
        </v-btn>
      </v-form>

      <div class="d-flex justify-space-between mt-3">
        <v-btn v-if="mode === 'verify'" variant="text" size="small" :disabled="loading" @click="toggleRecovery">
          {{ useRecovery ? 'ใช้รหัสจากแอป' : 'ใช้รหัสสำรอง' }}
        </v-btn>
        <span v-else />
        <v-btn variant="text" size="small" :disabled="loading" @click="emit('cancel')">ยกเลิก</v-btn>
      </div>
    </template>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import type { ApiRequestError } from '../../api/client';
import { useAuthStore } from '../../stores/authStore';
import type { AuthMeResponse, MfaSetupPayload } from '../../types/auth';

const props = defineProps<{ mode: 'verify' | 'setup'; initial?: MfaSetupPayload }>();
const emit = defineEmits<{
  done: [payload: AuthMeResponse];
  restart: [message: string];
  cancel: [];
}>();

const auth = useAuthStore();
const code = ref('');
const loading = ref(false);
const setupLoading = ref(false);
const errorMessage = ref('');
const useRecovery = ref(false);
const secret = ref(props.initial?.secret ?? '');
const qrSvg = ref(props.initial?.qr_svg ?? '');
const recoveryCodes = ref<string[]>([]);
const copied = ref(false);
const step = ref<'code' | 'recovery'>('code');
let finalPayload: AuthMeResponse | null = null;

const canSubmit = computed(() => (useRecovery.value ? code.value.trim().length >= 6 : code.value.length === 6));

function messageFor(error: unknown): string {
  const message = error instanceof Error ? error.message : '';

  return /[ก-๙]/.test(message) ? message : 'ดำเนินการไม่สำเร็จ กรุณาลองใหม่';
}

function handleFailure(error: unknown): void {
  const failure = error as ApiRequestError;
  if (failure.restart) {
    emit('restart', messageFor(error));

    return;
  }
  errorMessage.value = messageFor(error);
  code.value = '';
}

function toggleRecovery(): void {
  useRecovery.value = !useRecovery.value;
  code.value = '';
  errorMessage.value = '';
}

async function loadSetup(): Promise<void> {
  setupLoading.value = true;
  errorMessage.value = '';
  try {
    const payload = await auth.startMfaSetup();
    secret.value = payload.secret;
    qrSvg.value = payload.qr_svg;
  } catch (error) {
    handleFailure(error);
  } finally {
    setupLoading.value = false;
  }
}

async function submit(): Promise<void> {
  if (!canSubmit.value || loading.value) return;
  loading.value = true;
  errorMessage.value = '';
  try {
    if (props.mode === 'setup') {
      const { recovery_codes: codes, ...payload } = await auth.enableMfa(code.value);
      finalPayload = payload as AuthMeResponse;
      recoveryCodes.value = codes;
      step.value = 'recovery';
    } else {
      emit('done', await auth.verifyMfa(code.value.trim(), useRecovery.value));
    }
  } catch (error) {
    handleFailure(error);
  } finally {
    loading.value = false;
  }
}

async function copyCodes(): Promise<void> {
  try {
    await navigator.clipboard.writeText(recoveryCodes.value.join('\n'));
    copied.value = true;
  } catch {
    copied.value = false;
  }
}

function finish(): void {
  if (finalPayload) emit('done', finalPayload);
}

onMounted(() => {
  if (props.mode === 'setup' && !props.initial) void loadSetup();
});
</script>

<style scoped>
.mfa-challenge__steps {
  color: #475467;
  font-size: 14px;
  line-height: 1.8;
  padding-left: 20px;
}

.mfa-challenge__qr {
  display: flex;
  justify-content: center;
}

.mfa-challenge__qr :deep(svg) {
  height: 200px;
  width: 200px;
}

.mfa-challenge__secret {
  background: #f2f4f7;
  border-radius: 6px;
  display: inline-block;
  padding: 2px 8px;
  user-select: all;
  word-break: break-all;
}

.mfa-challenge__codes {
  display: grid;
  gap: 6px 16px;
  grid-template-columns: 1fr 1fr;
}
</style>
