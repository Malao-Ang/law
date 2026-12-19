<template>
  <v-dialog :model-value="modelValue" max-width="460" persistent :retain-focus="false" @update:model-value="emit('update:modelValue', $event)">
    <v-card rounded="lg">
      <v-card-title class="pt-5 px-6">ความปลอดภัยบัญชี</v-card-title>
      <v-card-text class="px-6">
        <template v-if="stage === 'confirm'">
          <p class="mb-4">เปลี่ยนมือถือที่ใช้แอปยืนยันตัวตน กรอกรหัส 6 หลักจากแอปเดิมก่อน แล้วสแกน QR ใหม่</p>
          <v-alert v-if="errorMessage" type="error" variant="tonal" density="compact" class="mb-4">{{ errorMessage }}</v-alert>
          <v-form @submit.prevent="start">
            <v-otp-input v-model="currentCode" type="number" length="6" variant="outlined" :disabled="loading" autofocus class="mb-3" @finish="start" />
            <div class="d-flex justify-end ga-2">
              <v-btn variant="text" :disabled="loading" @click="close">ยกเลิก</v-btn>
              <v-btn type="submit" color="primary" :loading="loading" :disabled="currentCode.length !== 6">ต่อไป</v-btn>
            </div>
          </v-form>
        </template>
        <MfaChallenge v-else :key="stage" mode="setup" :initial="payload ?? undefined" @done="close" @restart="onRestart" @cancel="close" />
      </v-card-text>
    </v-card>
  </v-dialog>
</template>

<script setup lang="ts">
import { ref, watch } from 'vue';
import { useAuthStore } from '../../stores/authStore';
import type { MfaSetupPayload } from '../../types/auth';
import MfaChallenge from './MfaChallenge.vue';

const props = defineProps<{ modelValue: boolean }>();
const emit = defineEmits<{ 'update:modelValue': [value: boolean] }>();

const auth = useAuthStore();
const stage = ref<'confirm' | 'setup'>('confirm');
const currentCode = ref('');
const loading = ref(false);
const payload = ref<MfaSetupPayload | null>(null);
const errorMessage = ref('');

watch(() => props.modelValue, (open) => {
  if (open) {
    stage.value = 'confirm';
    currentCode.value = '';
    errorMessage.value = '';
  }
});

async function start(): Promise<void> {
  if (currentCode.value.length !== 6 || loading.value) return;
  loading.value = true;
  errorMessage.value = '';
  try {
    // The server verifies the current code and arms the new secret; the QR is handed to the setup step.
    payload.value = await auth.startMfaSetup(currentCode.value);
    stage.value = 'setup';
  } catch (error) {
    errorMessage.value = error instanceof Error && /[ก-๙]/.test(error.message) ? error.message : 'ตรวจสอบรหัสไม่สำเร็จ กรุณาลองใหม่';
    currentCode.value = '';
  } finally {
    loading.value = false;
  }
}

function onRestart(message: string): void {
  errorMessage.value = message;
  stage.value = 'confirm';
}

function close(): void {
  emit('update:modelValue', false);
}
</script>
