<template>
  <v-main class="notice-page">
    <v-container class="py-10" style="max-width: 720px">
      <v-card border rounded="lg">
        <div class="notice-page__header">ระบบติดตามการกำกับดูแล</div>
        <v-card-text>
          <v-progress-linear v-if="loading" indeterminate color="primary" class="mb-4" />
          <v-alert v-if="error" type="error" variant="tonal">{{ error }}</v-alert>
          <template v-else-if="notice">
            <div class="text-h6 font-weight-bold mb-2">{{ notice.title }}</div>
            <div class="text-body-2 text-medium-emphasis mb-4">
              สถานะ {{ notice.status || 'ยังไม่ระบุ' }}
              <span v-if="notice.closed"> · ปิดงานแล้ว</span>
            </div>
            <div v-if="notice.hits.length === 0" class="text-medium-emphasis">ไม่มีกำหนดที่ยังเปิดอยู่</div>
            <v-list v-else density="comfortable" class="py-0">
              <v-list-item v-for="(hit, index) in notice.hits" :key="`${hit.display_date}-${index}`">
                <v-list-item-title>{{ hit.label }}</v-list-item-title>
                <v-list-item-subtitle>{{ hit.display_date }} ({{ daysPhrase(hit.days_left) }})</v-list-item-subtitle>
              </v-list-item>
            </v-list>
          </template>
        </v-card-text>
      </v-card>
    </v-container>
  </v-main>
</template>

<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { useRoute } from 'vue-router';
import { fetchOversightNotice } from '../../api/client';
import type { OversightNotice } from '../../types/oversight';

const props = defineProps<{ documentId: string }>();
const route = useRoute();
const loading = ref(false);
const error = ref('');
const notice = ref<OversightNotice | null>(null);

onMounted(() => {
  void load();
});

async function load(): Promise<void> {
  loading.value = true;
  error.value = '';
  try {
    notice.value = await fetchOversightNotice(props.documentId, window.location.search || route.fullPath.split('?')[1] || '');
  } catch (err) {
    error.value = err instanceof Error ? err.message : 'เปิดรายละเอียดไม่สำเร็จ';
  } finally {
    loading.value = false;
  }
}

function daysPhrase(days: number): string {
  if (days < 0) return `เกิน ${Math.abs(days).toLocaleString('th-TH')} วัน`;
  if (days === 0) return 'ครบกำหนดวันนี้';
  return `เหลือ ${days.toLocaleString('th-TH')} วัน`;
}
</script>

<style scoped>
.notice-page {
  min-height: 100vh;
  background: #f4f1ea;
}
.notice-page__header {
  background: #1e3a5f;
  color: #fff;
  font-weight: 700;
  padding: 16px 20px;
}
</style>
